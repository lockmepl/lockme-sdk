<?php

declare(strict_types=1);

namespace Lockme\SDK;

use DateTimeInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use JsonException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessToken;
use Lockme\OAuth2\Client\Provider\Lockme as LockmeProvider;
use RuntimeException;
use Symfony\Component\Lock\BlockingStoreInterface;
use Symfony\Component\Lock\Exception\InvalidArgumentException as LockInvalidArgumentException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\SemaphoreStore;
use UnexpectedValueException;

use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function sprintf;

use const FILTER_VALIDATE_INT;
use const JSON_THROW_ON_ERROR;

/**
 * LockMe SDK: authentication against the LockMe API and typed calls to its endpoints.
 *
 * The API calls use the access token given to them, falling back to the one loaded with
 * {@see loadAccessToken()} or obtained with {@see getTokenForCode()}. Every refusal of the API is thrown as
 * a subclass of {@see \Lockme\OAuth2\Client\Provider\Exception\LockmeIdentityProviderException}, chosen by
 * the HTTP status of the response.
 */
class Lockme
{
    private const STATE_SESSION_KEY = 'oauth2_lockme_state';
    private const REFRESH_LOCK = 'lockme-refresh-token';

    private readonly LockmeProvider $provider;

    private readonly LockFactory $lockFactory;

    private ?AccessToken $accessToken = null;

    /**
     * Besides the options of {@see LockmeProvider} the SDK accepts:
     *  - `provider`: a ready {@see LockmeProvider} to use instead of building one from the options
     *  - `tmp_dir`: directory of the lock files guarding the token refresh, when semaphores are not available
     *
     * `scopes` defaults to `['rooms_manage']`.
     *
     * @param array<string, mixed> $options       Options for the LockMe provider
     * @param array<string, mixed> $collaborators Collaborators of the provider, e.g. `['httpClient' => $client]`
     */
    public function __construct(array $options = [], array $collaborators = [])
    {
        if (!isset($options['scopes'])) {
            $options['scopes'] = ['rooms_manage'];
        }

        $provider = $options['provider'] ?? null;
        if (null !== $provider && !$provider instanceof LockmeProvider) {
            throw new InvalidArgumentException(sprintf('The "provider" option must be an instance of %s.', LockmeProvider::class));
        }

        $this->provider = $provider ?? new LockmeProvider($options, $collaborators);
        $this->lockFactory = new LockFactory($this->lockStore($options));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function lockStore(array $options = []): BlockingStoreInterface
    {
        try {
            return new SemaphoreStore();
        } catch (LockInvalidArgumentException) {
            // Semaphores are not supported on this platform
        }

        $tmpDir = $options['tmp_dir'] ?? null;

        return new FlockStore(is_string($tmpDir) ? $tmpDir : sys_get_temp_dir());
    }

    /**
     * Generates the authorization URL to redirect the user to and stores the state in the session.
     *
     * @param list<string>      $scopes  Requested scopes, the default scopes when empty
     * @param array<mixed>|null $session Session to keep the state in, `$_SESSION` when null
     *
     * @return string Redirect URL
     */
    public function getAuthorizationUrl(array $scopes = [], ?array &$session = null): string
    {
        if (null === $session) {
            $session = &$_SESSION;
        }
        $authorizationUrl = $this->provider->getAuthorizationUrl([
            'scope' => implode(' ', $scopes),
        ]);
        $session[self::STATE_SESSION_KEY] = $this->provider->getState();

        return $authorizationUrl;
    }

    /**
     * Exchanges the authorization code for an access token and keeps it as the default token.
     *
     * @param string      $code         Authorization code
     * @param string      $state        State received with the code
     * @param string|null $sessionState State stored by {@see getAuthorizationUrl()}, read from `$_SESSION` when null
     *
     * @throws RuntimeException          When the state does not match
     * @throws IdentityProviderException When the API refuses the code
     * @throws GuzzleException           When the request cannot be sent
     */
    public function getTokenForCode(string $code, string $state, ?string $sessionState = null): AccessToken
    {
        if (null === $sessionState) {
            $stored = $_SESSION[self::STATE_SESSION_KEY] ?? null;
            $sessionState = is_string($stored) ? $stored : null;
        }
        if ('' !== session_id() && isset($_SESSION[self::STATE_SESSION_KEY])) {
            unset($_SESSION[self::STATE_SESSION_KEY]);
        }
        if ($state !== $sessionState) {
            throw new RuntimeException('Wrong state');
        }

        return $this->fetchToken('authorization_code', ['code' => $code]);
    }

    /**
     * Refreshes the access token and keeps the new one as the default token.
     *
     * @param AccessToken|null $accessToken Token to refresh, the default token when null
     *
     * @throws RuntimeException          When there is no token to refresh
     * @throws IdentityProviderException When the API refuses the refresh token
     * @throws GuzzleException           When the request cannot be sent
     */
    public function refreshToken(?AccessToken $accessToken = null): AccessToken
    {
        $accessToken ??= $this->accessToken ?? throw new RuntimeException('No access token to refresh');

        return $this->fetchToken('refresh_token', ['refresh_token' => $accessToken->getRefreshToken()]);
    }

    /**
     * Sets the default access token, refreshing it when it has expired.
     *
     * @param string|AccessToken $token Access token, or its JSON representation
     *
     * @throws RuntimeException          When the token cannot be parsed
     * @throws IdentityProviderException When the API refuses the refresh token
     * @throws GuzzleException           When the request cannot be sent
     *
     * @deprecated use loadAccessToken() to avoid race conditions on token refreshing
     */
    public function setDefaultAccessToken(string|AccessToken $token): AccessToken
    {
        $this->accessToken = $this->parseToken($token);

        if ($this->accessToken->hasExpired()) {
            return $this->refreshToken();
        }

        return $this->accessToken;
    }

    /**
     * Loads the default access token and refreshes it when it has expired.
     *
     * The refresh is guarded by a lock, and the token is loaded again once the lock is acquired, so that
     * concurrent processes refresh the token once. The refreshed token is handed to `$save`.
     *
     * @param callable(): (string|AccessToken) $load Returns the stored token, or its JSON representation
     * @param callable(AccessToken): void|null $save Stores the refreshed token
     *
     * @throws RuntimeException          When the loaded token cannot be parsed
     * @throws IdentityProviderException When the API refuses the refresh token
     * @throws GuzzleException           When the request cannot be sent
     */
    public function loadAccessToken(callable $load, ?callable $save = null): AccessToken
    {
        $token = $this->reloadToken($load);

        if ($token->hasExpired()) {
            $lock = $this->lockFactory->createLock(self::REFRESH_LOCK);
            $lock->acquire(true);
            try {
                $token = $this->reloadToken($load);

                if ($token->hasExpired()) {
                    $token = $this->refreshToken();
                    if (null !== $save) {
                        $save($token);
                    }
                }
            } finally {
                $lock->release();
            }
        }

        return $token;
    }

    /**
     * Obtains a token from the API and keeps it as the default token.
     *
     * @param array<string, mixed> $params
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    private function fetchToken(string $grant, array $params): AccessToken
    {
        $token = $this->provider->getAccessToken($grant, $params);
        if (!$token instanceof AccessToken) {
            throw new UnexpectedValueException(sprintf('Expected %s from the provider, got %s', AccessToken::class, get_debug_type($token)));
        }

        return $this->accessToken = $token;
    }

    /**
     * @param callable(): mixed $load
     *
     * @throws RuntimeException When the loaded token cannot be parsed
     */
    private function reloadToken(callable $load): AccessToken
    {
        $token = $load();
        if (!is_string($token) && !$token instanceof AccessToken) {
            throw new RuntimeException('Incorrect access token');
        }

        return $this->accessToken = $this->parseToken($token);
    }

    /**
     * @throws RuntimeException When the JSON representation cannot be parsed
     */
    private function parseToken(string|AccessToken $token): AccessToken
    {
        if ($token instanceof AccessToken) {
            return $token;
        }

        try {
            $options = json_decode($token, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Incorrect access token', 0, $e);
        }
        if (!is_array($options)) {
            throw new RuntimeException('Incorrect access token');
        }

        try {
            return new AccessToken($options);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Incorrect access token', 0, $e);
        }
    }

    /**
     * Calls the /test endpoint.
     *
     * @return string "OK"
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function Test(AccessToken|string|null $accessToken = null): string
    {
        return $this->requestString('GET', '/test', $accessToken);
    }

    /**
     * Lists the rooms the token gives access to.
     *
     * @return list<array<string, mixed>>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function RoomList(AccessToken|string|null $accessToken = null): array
    {
        return $this->requestList('GET', '/rooms', $accessToken);
    }

    /**
     * Gets the room details.
     *
     * @return array<string, mixed>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function GetRoom(int $roomId, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('GET', "/room/$roomId", $accessToken);
    }

    /**
     * Updates the room details.
     *
     * @param array<string, mixed> $data Room data (currently only `calendarMargin`)
     *
     * @return array<string, mixed> The updated room
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function EditRoom(int $roomId, array $data, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('POST', "/room/$roomId", $accessToken, $data);
    }

    /**
     * Gets the booking details.
     *
     * @param string|int $id Booking ID, or `ext/{id}` for the external ID set via the API
     *
     * @return array<string, mixed>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function Reservation(int $roomId, string|int $id, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('GET', "/room/$roomId/reservation/$id", $accessToken);
    }

    /**
     * Adds a booking.
     *
     * @param array<string, mixed> $data Booking data with at least `roomid`, `date` (Y-m-d) and `hour` (H:i:s)
     *
     * @return int ID of the new booking
     *
     * @throws RuntimeException          When `roomid`, `date` or `hour` is missing
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function AddReservation(array $data, AccessToken|string|null $accessToken = null): int
    {
        $roomId = filter_var($data['roomid'] ?? null, FILTER_VALIDATE_INT);
        if (false === $roomId || $roomId <= 0) {
            throw new RuntimeException('No room ID');
        }
        if (empty($data['date'])) {
            throw new RuntimeException('No date');
        }
        if (empty($data['hour'])) {
            throw new RuntimeException('No hour');
        }

        return $this->requestInt('PUT', "/room/$roomId/reservation", $accessToken, $data);
    }

    /**
     * Deletes a booking.
     *
     * @param string|int $id Booking ID, or `ext/{id}` for the external ID set via the API
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function DeleteReservation(int $roomId, string|int $id, AccessToken|string|null $accessToken = null): bool
    {
        return $this->requestBool('DELETE', "/room/$roomId/reservation/$id", $accessToken);
    }

    /**
     * Edits a booking.
     *
     * @param string|int           $id   Booking ID, or `ext/{id}` for the external ID set via the API
     * @param array<string, mixed> $data Booking data
     *
     * @return array<string, mixed> The updated booking
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function EditReservation(int $roomId, string|int $id, array $data, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('POST', "/room/$roomId/reservation/$id", $accessToken, $data);
    }

    /**
     * Moves a booking to another room, date or hour.
     *
     * @param string|int           $id   Booking ID, or `ext/{id}` for the external ID set via the API
     * @param array<string, mixed> $data Move data: `roomid`, `date` (Y-m-d) and `hour` (H:i:s)
     *
     * @return array<string, mixed> The moved booking
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function MoveReservation(int $roomId, string|int $id, array $data, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('POST', "/room/$roomId/reservation/$id/move", $accessToken, $data);
    }

    /**
     * Lists the bookings of the room on the given date.
     *
     * @return list<array<string, mixed>>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function GetReservations(int $roomId, DateTimeInterface $date, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestList('GET', "/room/$roomId/reservations/" . $date->format('Y-m-d'), $accessToken);
    }

    /**
     * Gets the user the access token belongs to.
     *
     * @throws RuntimeException          When there is no access token
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function getResourceOwner(AccessToken|string|null $accessToken = null): ResourceOwnerInterface
    {
        $token = $this->token($accessToken);
        if (is_string($token)) {
            $token = new AccessToken(['access_token' => $token]);
        }

        return $this->provider->getResourceOwner($token);
    }

    /**
     * Gets the callback message details.
     *
     * @return array<string, mixed>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function GetMessage(int $messageId, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('GET', "/message/$messageId", $accessToken);
    }

    /**
     * Marks the callback message as read.
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function MarkMessageRead(int $messageId, AccessToken|string|null $accessToken = null): bool
    {
        return $this->requestBool('POST', "/message/$messageId", $accessToken);
    }

    /**
     * Gets the settings of the room on the given date.
     *
     * @return array<string, mixed>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function GetDateSettings(int $roomId, DateTimeInterface $date, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('GET', "/room/$roomId/date/" . $date->format('Y-m-d'), $accessToken);
    }

    /**
     * Sets the settings of the room on the given date.
     *
     * @param list<array<string, mixed>> $settings Hour settings, each with `hour` (H:i:s) and `pricers`
     *
     * @return array<string, mixed> The updated settings
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function SetDateSettings(int $roomId, DateTimeInterface $date, array $settings, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('POST', "/room/$roomId/date/" . $date->format('Y-m-d'), $accessToken, $settings);
    }

    /**
     * Removes the custom settings of the room on the given date, restoring the weekday settings.
     *
     * @return array<string, mixed> `['action' => 'deleted']`, or `['action' => 'none']` when there were none
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function RemoveDateSettings(int $roomId, DateTimeInterface $date, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('DELETE', "/room/$roomId/date/" . $date->format('Y-m-d'), $accessToken);
    }

    /**
     * Gets the settings of the room on the given weekday.
     *
     * @param int $day 0 - Monday, 1 - Tuesday, ..., 6 - Sunday
     *
     * @return array<string, mixed>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function GetDaySettings(int $roomId, int $day, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('GET', "/room/$roomId/day/$day", $accessToken);
    }

    /**
     * Sets the settings of the room on the given weekday.
     *
     * @param int                        $day      0 - Monday, 1 - Tuesday, ..., 6 - Sunday
     * @param list<array<string, mixed>> $settings Hour settings, each with `hour` (H:i:s) and `pricers`
     *
     * @return array<string, mixed> The updated settings
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function SetDaySettings(int $roomId, int $day, array $settings, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('POST', "/room/$roomId/day/$day", $accessToken, $settings);
    }

    /**
     * Lists the departments the token gives access to.
     *
     * @return list<array<string, mixed>>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function DepartmentList(AccessToken|string|null $accessToken = null): array
    {
        return $this->requestList('GET', '/departments', $accessToken);
    }

    /**
     * Gets the department details.
     *
     * @return array<string, mixed>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function GetDepartment(int $departmentId, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('GET', "/department/$departmentId", $accessToken);
    }

    /**
     * Lists the discount codes of the partners the authorized user belongs to.
     *
     * @return list<array<string, mixed>>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function CodeList(AccessToken|string|null $accessToken = null): array
    {
        return $this->requestList('GET', '/codes', $accessToken);
    }

    /**
     * Gets the discount code details together with the bookings it counts as used.
     *
     * @return array<string, mixed>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function GetCode(string $code, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('GET', '/codes/' . rawurlencode($code), $accessToken);
    }

    /**
     * Creates discount codes.
     *
     * @param array<string, mixed> $data Code data: `partner`, `rooms`, `value`, `currency` (amount code when set,
     *                                   percent code otherwise), `valid` (Y-m-d), `limit`, `days`, `code`,
     *                                   `description` and `number` of codes to create
     *
     * @return list<string> The created codes
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function AddCodes(array $data, AccessToken|string|null $accessToken = null): array
    {
        $codes = $this->requestArray('PUT', '/codes', $accessToken, $data)['codes'] ?? null;
        if (!is_array($codes) || !array_is_list($codes)) {
            throw self::unexpected('PUT', '/codes', 'an object with a list of codes', $codes);
        }
        foreach ($codes as $code) {
            if (!is_string($code)) {
                throw self::unexpected('PUT', '/codes', 'an object with a list of codes', $codes);
            }
        }

        /** @var list<string> $list */
        $list = $codes;

        return $list;
    }

    /**
     * Changes a discount code. A field left out keeps its current value.
     *
     * @param array<string, mixed> $data Code data: `valid` (Y-m-d, null removes the expiration), `limit`,
     *                                   `description`, `days` or `active`
     *
     * @return array<string, mixed> The updated code
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function EditCode(string $code, array $data, AccessToken|string|null $accessToken = null): array
    {
        return $this->requestArray('POST', '/codes/' . rawurlencode($code), $accessToken, $data);
    }

    /**
     * Deactivates a discount code. The code is kept, so that the bookings it was used for keep it.
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     */
    public function DeactivateCode(string $code, AccessToken|string|null $accessToken = null): bool
    {
        return $this->requestBool('DELETE', '/codes/' . rawurlencode($code), $accessToken);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     * @throws UnexpectedValueException  When the API does not answer with a JSON object
     */
    private function requestArray(string $method, string $url, AccessToken|string|null $accessToken, mixed $body = null): array
    {
        $result = $this->request($method, $url, $accessToken, $body);
        if (!is_array($result)) {
            throw self::unexpected($method, $url, 'an object', $result);
        }

        /** @var array<string, mixed> $object */
        $object = $result;

        return $object;
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     * @throws UnexpectedValueException  When the API does not answer with a JSON array of objects
     */
    private function requestList(string $method, string $url, AccessToken|string|null $accessToken): array
    {
        $result = $this->request($method, $url, $accessToken);
        if (!is_array($result) || !array_is_list($result)) {
            throw self::unexpected($method, $url, 'a list', $result);
        }
        foreach ($result as $item) {
            if (!is_array($item)) {
                throw self::unexpected($method, $url, 'a list of objects', $result);
            }
        }

        /** @var list<array<string, mixed>> $list */
        $list = $result;

        return $list;
    }

    /**
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     * @throws UnexpectedValueException  When the API does not answer with a JSON integer
     */
    private function requestInt(string $method, string $url, AccessToken|string|null $accessToken, mixed $body = null): int
    {
        $result = $this->request($method, $url, $accessToken, $body);
        if (!is_int($result)) {
            throw self::unexpected($method, $url, 'an integer', $result);
        }

        return $result;
    }

    /**
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     * @throws UnexpectedValueException  When the API does not answer with a JSON boolean
     */
    private function requestBool(string $method, string $url, AccessToken|string|null $accessToken): bool
    {
        $result = $this->request($method, $url, $accessToken);
        if (!is_bool($result)) {
            throw self::unexpected($method, $url, 'a boolean', $result);
        }

        return $result;
    }

    /**
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     * @throws UnexpectedValueException  When the API does not answer with a JSON string
     */
    private function requestString(string $method, string $url, AccessToken|string|null $accessToken): string
    {
        $result = $this->request($method, $url, $accessToken);
        if (!is_string($result)) {
            throw self::unexpected($method, $url, 'a string', $result);
        }

        return $result;
    }

    /**
     * Executes an authenticated API request and returns the parsed response body.
     *
     * @throws RuntimeException          When there is no access token
     * @throws InvalidArgumentException  When the body cannot be JSON encoded
     * @throws IdentityProviderException When the API refuses the request
     * @throws GuzzleException           When the request cannot be sent
     * @throws UnexpectedValueException  When the response body is not valid JSON
     */
    private function request(string $method, string $url, AccessToken|string|null $accessToken, mixed $body = null): mixed
    {
        try {
            return $this->provider->executeRequest($method, $url, $this->token($accessToken), $body);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The request body cannot be JSON encoded: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @throws RuntimeException When neither a token is given nor a default token is set
     */
    private function token(AccessToken|string|null $accessToken): AccessToken|string
    {
        return $accessToken ?: $this->accessToken ?? throw new RuntimeException('No access token');
    }

    private static function unexpected(string $method, string $url, string $expected, mixed $result): UnexpectedValueException
    {
        return new UnexpectedValueException(sprintf('Expected %s from %s %s, got %s', $expected, $method, $url, get_debug_type($result)));
    }
}
