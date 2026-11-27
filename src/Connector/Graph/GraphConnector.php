<?php
namespace AdmidioPlugin\Provisioning\Connector\Graph;

use AdmidioPlugin\Provisioning\Connector\Account;
use AdmidioPlugin\Provisioning\Connector\Connector;
use AdmidioPlugin\Provisioning\Connector\ConnectorError;
use AdmidioPlugin\Provisioning\Connector\GroupState;
use AdmidioPlugin\Provisioning\Connector\HttpClient;

/**
 * Connector for Microsoft Entra ID (Azure AD / Microsoft 365) through the Microsoft Graph API v1.0.
 *
 * Admidio signs in as an app registration of the tenant with the client credentials grant. The app
 * needs the application permissions User.ReadWrite.All and Group.ReadWrite.All (granted by an
 * administrator); deleting or changing users with administrator roles additionally needs a
 * directory role, which Admidio should not have.
 *
 * The account name is the userPrincipalName. A name without "@" gets the configured domain, which
 * must be a verified domain of the tenant. New users get a random password that they have to change
 * at their first sign-in; in practice they reset it themselves (SSPR) or sign in through a federated
 * domain, for example with Admidio as identity provider.
 *
 * Graph has no externalId for users. If an extension attribute is configured, the usr_uuid is kept
 * in onPremisesExtensionAttributes.extensionAttributeN (writable for cloud-only users) and accounts
 * are found by it; otherwise only by their userPrincipalName. Groups keep the pvg_uuid in their
 * uniqueName, Graph's immutable alternate key, and are found by it or by their display name.
 */
class GraphConnector extends Connector
{
    public const CLOUD_GLOBAL = 'global';
    public const CLOUD_USGOV = 'usgov';
    public const CLOUD_CHINA = 'china';

    public const GROUP_SECURITY = 'security';
    public const GROUP_M365 = 'microsoft365';

    /** Login and Graph host of each national cloud. */
    private const CLOUDS = array(
        self::CLOUD_GLOBAL => array('https://login.microsoftonline.com', 'https://graph.microsoft.com'),
        self::CLOUD_USGOV => array('https://login.microsoftonline.us', 'https://graph.microsoft.us'),
        self::CLOUD_CHINA => array('https://login.chinacloudapi.cn', 'https://microsoftgraph.chinacloudapi.cn')
    );

    /** Members per PATCH with members@odata.bind; Graph accepts at most 20. */
    public const MEMBER_CHUNK = 20;

    /** Attributes Graph keeps as a collection of strings. */
    private const COLLECTION_ATTRIBUTES = array('businessPhones', 'otherMails');

    /** Prefix of the uniqueName of groups Admidio created. */
    private const UNIQUE_NAME_PREFIX = 'admidio-';

    protected HttpClient $http;
    private string $loginHost;
    private string $graphBase;
    private ?string $accessToken = null;

    public function __construct(array $config, array $secrets, bool $allowPrivateNetwork = false, ?callable $transport = null)
    {
        parent::__construct($config, $secrets, $allowPrivateNetwork);
        $this->http = new HttpClient($allowPrivateNetwork, $transport);
        [$this->loginHost, $graphHost] = self::CLOUDS[(string) ($config['cloud'] ?? '')] ?? self::CLOUDS[self::CLOUD_GLOBAL];
        $this->graphBase = $graphHost . '/v1.0';
    }

    public static function getLabel(): string
    {
        return 'PLG_PROVISIONING_CONNECTOR_GRAPH';
    }

    public static function getConfigFields(): array
    {
        return array(
            'tenant_id' => array('type' => 'string', 'label' => 'PLG_PROVISIONING_GRAPH_TENANT_ID',
                'description' => 'PLG_PROVISIONING_GRAPH_TENANT_ID_DESC', 'required' => true),
            'client_id' => array('type' => 'string', 'label' => 'PLG_PROVISIONING_OAUTH_CLIENT_ID', 'required' => true),
            'client_secret' => array('type' => 'string', 'secret' => true, 'label' => 'PLG_PROVISIONING_OAUTH_CLIENT_SECRET',
                'description' => 'PLG_PROVISIONING_GRAPH_CLIENT_SECRET_DESC'),
            'cloud' => array('type' => 'enum', 'label' => 'PLG_PROVISIONING_GRAPH_CLOUD', 'default' => self::CLOUD_GLOBAL,
                'values' => array(
                    self::CLOUD_GLOBAL => 'PLG_PROVISIONING_GRAPH_CLOUD_GLOBAL',
                    self::CLOUD_USGOV => 'PLG_PROVISIONING_GRAPH_CLOUD_USGOV',
                    self::CLOUD_CHINA => 'PLG_PROVISIONING_GRAPH_CLOUD_CHINA'
                )),
            'upn_domain' => array('type' => 'string', 'label' => 'PLG_PROVISIONING_GRAPH_UPN_DOMAIN',
                'description' => 'PLG_PROVISIONING_GRAPH_UPN_DOMAIN_DESC'),
            'key_attribute' => array('type' => 'integer', 'default' => 0, 'label' => 'PLG_PROVISIONING_GRAPH_KEY_ATTRIBUTE',
                'description' => 'PLG_PROVISIONING_GRAPH_KEY_ATTRIBUTE_DESC'),
            'group_type' => array('type' => 'enum', 'label' => 'PLG_PROVISIONING_GRAPH_GROUP_TYPE', 'default' => self::GROUP_SECURITY,
                'values' => array(
                    self::GROUP_SECURITY => 'PLG_PROVISIONING_GRAPH_GROUP_SECURITY',
                    self::GROUP_M365 => 'PLG_PROVISIONING_GRAPH_GROUP_M365'
                )),
            'delete_inactive' => array('type' => 'boolean', 'default' => false, 'label' => 'PLG_PROVISIONING_SCIM_DELETE_INACTIVE',
                'description' => 'PLG_PROVISIONING_GRAPH_DELETE_INACTIVE_DESC')
        );
    }

    public static function getAttributeTargets(): array
    {
        return array(
            'givenName' => 'PLG_PROVISIONING_SCIM_GIVEN_NAME',
            'surname' => 'PLG_PROVISIONING_SCIM_FAMILY_NAME',
            'displayName' => 'PLG_PROVISIONING_SCIM_DISPLAY_NAME',
            'jobTitle' => 'PLG_PROVISIONING_SCIM_TITLE',
            'department' => 'PLG_PROVISIONING_SCIM_DEPARTMENT',
            'companyName' => 'PLG_PROVISIONING_SCIM_ORGANIZATION',
            'employeeId' => 'PLG_PROVISIONING_SCIM_EMPLOYEE_NUMBER',
            'officeLocation' => 'PLG_PROVISIONING_ATTR_OFFICE',
            'mail' => 'PLG_PROVISIONING_SCIM_EMAIL',
            'otherMails' => 'PLG_PROVISIONING_ATTR_OTHER_EMAILS',
            'businessPhones' => 'PLG_PROVISIONING_SCIM_PHONE',
            'mobilePhone' => 'PLG_PROVISIONING_ATTR_MOBILE_PHONE',
            'streetAddress' => 'PLG_PROVISIONING_ATTR_ADDRESS',
            'postalCode' => 'PLG_PROVISIONING_ATTR_POSTAL_CODE',
            'city' => 'PLG_PROVISIONING_ATTR_CITY',
            'state' => 'PLG_PROVISIONING_ATTR_STATE',
            'country' => 'PLG_PROVISIONING_ATTR_COUNTRY',
            'usageLocation' => 'PLG_PROVISIONING_ATTR_USAGE_LOCATION',
            'preferredLanguage' => 'PLG_PROVISIONING_SCIM_PREFERRED_LANGUAGE'
        );
    }

    /**
     * The private address goes to otherMails: mail is the mailbox address in the tenant, which
     * Exchange Online sets itself for licensed users.
     */
    public static function getDefaultAttributeMapping(): array
    {
        return array(
            'givenName' => 'FIRST_NAME',
            'surname' => 'LAST_NAME',
            'displayName' => 'fullname',
            'otherMails' => 'EMAIL'
        );
    }

    public function getCapabilities(): array
    {
        return array(
            'accounts' => true,
            'deactivate' => empty($this->config['delete_inactive']),
            'groups' => true,
            'deleteGroups' => true,
            'memberKey' => self::MEMBER_KEY_REMOTE_ID,
            'verify' => true
        );
    }

    public function test(): array
    {
        $this->expect($this->request('GET', 'users', null, array('$top' => '1', '$select' => 'id')));
        $this->expect($this->request('GET', 'groups', null, array('$top' => '1', '$select' => 'id')));

        // reading the organization needs no permission beyond User.Read.All, but is not essential
        $organization = $this->request('GET', 'organization', null, array('$select' => 'displayName,verifiedDomains'));
        $details = array('users' => 'OK', 'groups' => 'OK');
        if ($organization['status'] === 200) {
            $tenant = (array) ($organization['body']['value'][0] ?? array());
            $details['tenant'] = (string) ($tenant['displayName'] ?? '?');
            $domain = strtolower((string) ($this->config['upn_domain'] ?? ''));
            if ($domain !== '') {
                $verified = array_map(
                    static fn ($entry): string => strtolower((string) ($entry['name'] ?? '')),
                    (array) ($tenant['verifiedDomains'] ?? array())
                );
                $details['domain'] = in_array($domain, $verified, true) ? 'verified' : 'NOT a verified domain of the tenant';
            }
        }
        return $details;
    }

    public function findAccount(Account $account): ?string
    {
        $keyAttribute = $this->keyAttribute();
        if ($keyAttribute !== null) {
            $found = $this->findUsers('onPremisesExtensionAttributes/' . $keyAttribute . ' eq ' . self::literal($account->key), true);
            if (count($found) > 1) {
                throw ConnectorError::conflict('Several accounts on Microsoft Graph carry the key of "' . $account->name . '".');
            }
            if ($found !== array()) {
                return (string) $found[0]['id'];
            }
        }

        $upn = $this->userPrincipalName($account);
        $found = $this->findUsers('userPrincipalName eq ' . self::literal($upn), false);
        if ($found === array()) {
            return null;
        }
        if ($keyAttribute !== null) {
            $storedKey = (string) ($found[0]['onPremisesExtensionAttributes'][$keyAttribute] ?? '');
            if ($storedKey !== '' && $storedKey !== $account->key) {
                throw ConnectorError::conflict('The account name "' . $upn . '" belongs to another account on Microsoft Graph.');
            }
        }
        return (string) $found[0]['id'];
    }

    public function createAccount(Account $account): string
    {
        $upn = $this->userPrincipalName($account);
        $resource = $this->userResource($account) + array(
            'userPrincipalName' => $upn,
            'mailNickname' => self::mailNickname(strstr($upn, '@', true) ?: $upn, $account->key),
            'passwordProfile' => array(
                'forceChangePasswordNextSignIn' => true,
                'password' => self::randomPassword()
            )
        );
        $resource['displayName'] ??= $account->name;

        $response = $this->request('POST', 'users', $resource);
        if ($response['status'] === 400 && str_contains($response['message'], 'already exists')) {
            // created in the meantime or by somebody else: take it over like findAccount() would
            $remoteId = $this->findAccount($account);
            if ($remoteId === null) {
                throw ConnectorError::conflict('Microsoft Graph refused the account "' . $upn . '" as a duplicate: ' . $response['message']);
            }
            $this->updateAccount($remoteId, $account);
            return $remoteId;
        }
        $this->expect($response, array(201));

        return (string) ($response['body']['id'] ?? '');
    }

    public function updateAccount(string $remoteId, Account $account): void
    {
        $resource = $this->userResource($account) + array('userPrincipalName' => $this->userPrincipalName($account));
        $this->expect($this->request('PATCH', 'users/' . rawurlencode($remoteId), $resource), array(204));
    }

    public function deactivateAccount(string $remoteId, Account $account): void
    {
        $this->expect($this->request('PATCH', 'users/' . rawurlencode($remoteId), array('accountEnabled' => false)), array(204));
    }

    /**
     * Deleted users stay in the recycle bin of the tenant for 30 days.
     */
    public function deleteAccount(string $remoteId): void
    {
        $this->expect($this->request('DELETE', 'users/' . rawurlencode($remoteId)), array(204, 404));
    }

    public function findGroup(GroupState $group): ?string
    {
        $response = $this->request('GET', "groups(uniqueName='" . rawurlencode(self::escape(self::uniqueName($group))) . "')",
            null, array('$select' => 'id'));
        if ($response['status'] === 200) {
            return (string) ($response['body']['id'] ?? '');
        }
        $this->expect($response, array(404));

        // a group created by hand before Admidio managed it
        $response = $this->request('GET', 'groups', null, array(
            '$filter' => 'displayName eq ' . self::literal($group->name),
            '$select' => 'id,uniqueName'
        ));
        $this->expect($response);
        $found = (array) ($response['body']['value'] ?? array());
        if (count($found) > 1) {
            throw ConnectorError::conflict('Several groups on Microsoft Graph are called "' . $group->name . '".');
        }
        if ($found === array()) {
            return null;
        }
        if ((string) ($found[0]['uniqueName'] ?? '') !== '') {
            throw ConnectorError::conflict('The group name "' . $group->name . '" belongs to another group on Microsoft Graph.');
        }
        return (string) $found[0]['id'];
    }

    public function createGroup(GroupState $group): string
    {
        $microsoft365 = ($this->config['group_type'] ?? '') === self::GROUP_M365;
        $response = $this->request('POST', 'groups', array(
            'displayName' => $group->name,
            'uniqueName' => self::uniqueName($group),
            'mailNickname' => self::mailNickname($group->name, $group->key),
            'mailEnabled' => $microsoft365,
            'securityEnabled' => !$microsoft365,
            'groupTypes' => $microsoft365 ? array('Unified') : array()
        ));
        if ($response['status'] === 400 && str_contains($response['message'], 'already exists')) {
            $remoteId = $this->findGroup($group);
            if ($remoteId === null) {
                throw ConnectorError::conflict('Microsoft Graph refused the group "' . $group->name . '" as a duplicate: ' . $response['message']);
            }
            return $remoteId;
        }
        $this->expect($response, array(201));

        return (string) ($response['body']['id'] ?? '');
    }

    /**
     * Only the display name changes; mailNickname and uniqueName stay as they were created.
     */
    public function updateGroup(string $remoteId, GroupState $group): void
    {
        $this->expect($this->request('PATCH', 'groups/' . rawurlencode($remoteId), array('displayName' => $group->name)), array(204));
    }

    public function deleteGroup(string $remoteId): void
    {
        $this->expect($this->request('DELETE', 'groups/' . rawurlencode($remoteId)), array(204, 404));
    }

    /**
     * Members are added 20 at a time. If one of them is a member already, Graph refuses the whole
     * portion; it is then added one by one, ignoring those that are members.
     */
    public function changeMembers(string $remoteId, GroupState $group, array $add, array $remove): void
    {
        $groupPath = 'groups/' . rawurlencode($remoteId);

        foreach (array_chunk(array_values($add), self::MEMBER_CHUNK) as $portion) {
            $response = $this->request('PATCH', $groupPath, array(
                'members@odata.bind' => array_map(fn (string $id): string => $this->directoryObject($id), $portion)
            ));
            if ($response['status'] === 400 && self::isAlreadyMember($response)) {
                foreach ($portion as $userId) {
                    $single = $this->request('POST', $groupPath . '/members/$ref', array('@odata.id' => $this->directoryObject($userId)));
                    if (!($single['status'] === 400 && self::isAlreadyMember($single))) {
                        $this->expectMemberChange($single, $remoteId);
                    }
                }
                continue;
            }
            $this->expectMemberChange($response, $remoteId);
        }

        foreach ($remove as $userId) {
            $response = $this->request('DELETE', $groupPath . '/members/' . rawurlencode($userId) . '/$ref');
            // 404: not a member (any more)
            $this->expect($response, array(204, 404));
        }
    }

    public function verifyAccount(string $remoteId, Account $account): bool
    {
        $response = $this->request('GET', 'users/' . rawurlencode($remoteId), null, array('$select' => 'id,accountEnabled'));
        if ($response['status'] === 404) {
            return false;
        }
        $this->expect($response);
        return (bool) ($response['body']['accountEnabled'] ?? true) === $account->active;
    }

    public function readGroupMembers(string $remoteId): ?array
    {
        $members = array();
        $response = $this->request('GET', 'groups/' . rawurlencode($remoteId) . '/members/microsoft.graph.user', null,
            array('$select' => 'id', '$top' => '999'));
        while (true) {
            if ($response['status'] === 404) {
                throw ConnectorError::missing('The group ' . $remoteId . ' does not exist on Microsoft Graph.');
            }
            $this->expect($response);
            foreach ((array) ($response['body']['value'] ?? array()) as $member) {
                $members[] = (string) ($member['id'] ?? '');
            }
            $next = (string) ($response['body']['@odata.nextLink'] ?? '');
            if ($next === '') {
                return $members;
            }
            $response = $this->request('GET', $next);
        }
    }

    /**
     * The attributes of a user as Graph expects them in POST and PATCH.
     *
     * @return array<string,mixed>
     */
    private function userResource(Account $account): array
    {
        $resource = array('accountEnabled' => $account->active);
        $targets = self::getAttributeTargets();
        foreach ($account->attributes as $path => $value) {
            if (!isset($targets[$path])) {
                continue;
            }
            $resource[$path] = in_array($path, self::COLLECTION_ATTRIBUTES, true) ? array($value) : $value;
        }

        $keyAttribute = $this->keyAttribute();
        if ($keyAttribute !== null) {
            $resource['onPremisesExtensionAttributes'] = array($keyAttribute => $account->key);
        }
        return $resource;
    }

    /**
     * The account name, completed with the configured domain if it has none.
     */
    private function userPrincipalName(Account $account): string
    {
        if (str_contains($account->name, '@')) {
            return $account->name;
        }
        $domain = trim((string) ($this->config['upn_domain'] ?? ''), " @\t");
        if ($domain === '') {
            throw ConnectorError::invalid('The account name "' . $account->name . '" has no domain, and no domain for user principal names is configured.');
        }
        return $account->name . '@' . $domain;
    }

    /**
     * Name of the extension attribute that holds the usr_uuid, or null if none is configured.
     */
    private function keyAttribute(): ?string
    {
        $number = (int) ($this->config['key_attribute'] ?? 0);
        return $number >= 1 && $number <= 15 ? 'extensionAttribute' . $number : null;
    }

    /**
     * Users matching a filter. Filters on extension attributes are advanced queries, which Graph
     * answers only with ConsistencyLevel: eventual and $count.
     *
     * @return array<int,array<string,mixed>>
     */
    private function findUsers(string $filter, bool $advanced): array
    {
        $query = array('$filter' => $filter, '$select' => 'id,userPrincipalName,onPremisesExtensionAttributes');
        if ($advanced) {
            $query['$count'] = 'true';
        }
        $response = $this->request('GET', 'users', null, $query, $advanced ? array('ConsistencyLevel: eventual') : array());
        $this->expect($response);
        return array_values((array) ($response['body']['value'] ?? array()));
    }

    private function directoryObject(string $id): string
    {
        return $this->graphBase . '/directoryObjects/' . rawurlencode($id);
    }

    /**
     * Graph is eventually consistent: a user created a moment ago may not be known to the group yet.
     * A 404 while adding members is therefore retried rather than looked up again.
     *
     * @param array{status: int, code: string, message: string, body: array<string,mixed>|null} $response
     */
    private function expectMemberChange(array $response, string $groupId): void
    {
        if ($response['status'] === 404) {
            throw ConnectorError::retry('Microsoft Graph does not know the group ' . $groupId . ' or one of the new members yet: ' . $response['message'], 30);
        }
        $this->expect($response, array(204));
    }

    /**
     * @param array{status: int, code: string, message: string, body: array<string,mixed>|null} $response
     */
    private static function isAlreadyMember(array $response): bool
    {
        return str_contains($response['message'], 'already exist');
    }

    /**
     * Send a Graph request with an access token. A token that expired during a long run is
     * replaced once.
     *
     * @param array<string,mixed>|null $body
     * @param array<string,string> $query
     * @param array<int,string> $extraHeaders
     * @return array{status: int, code: string, message: string, body: array<string,mixed>|null}
     */
    private function request(string $method, string $path, ?array $body = null, array $query = array(), array $extraHeaders = array()): array
    {
        if (str_starts_with($path, 'https://')) {
            // a nextLink: only ever follow it to the Graph host the request went to
            if (!str_starts_with($path, $this->graphBase . '/')) {
                throw ConnectorError::invalid('Microsoft Graph returned a paging link to another host.');
            }
            $url = $path;
        } else {
            $url = $this->graphBase . '/' . $path;
        }
        if ($query !== array()) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $payload = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = array_merge(array('Accept: application/json'), $extraHeaders);
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        $response = $this->http->send($method, $url, array_merge($headers, array('Authorization: Bearer ' . $this->token())), $payload);
        if ($response[0] === 401) {
            $this->accessToken = null;
            $response = $this->http->send($method, $url, array_merge($headers, array('Authorization: Bearer ' . $this->token())), $payload);
        }

        [$status, $responseHeaders, $responseBody] = $response;
        $decoded = json_decode($responseBody, true);
        $decoded = is_array($decoded) ? $decoded : null;
        $code = (string) ($decoded['error']['code'] ?? '');
        $message = (string) ($decoded['error']['message'] ?? '');

        if ($status === 403) {
            throw ConnectorError::target('HTTP 403: the app registration lacks a permission (User.ReadWrite.All, Group.ReadWrite.All)'
                . ($message === '' ? '.' : ': ' . mb_substr($message, 0, 300)));
        }
        HttpClient::raiseForStatus($status, $responseHeaders, $message);

        return array('status' => $status, 'code' => $code, 'message' => $message, 'body' => $decoded);
    }

    /**
     * An access token of the app registration (client credentials grant). It is kept in memory for
     * this run only and never stored.
     */
    private function token(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        $tenant = trim((string) ($this->config['tenant_id'] ?? ''));
        if ($tenant === '' || (string) ($this->config['client_id'] ?? '') === '') {
            throw ConnectorError::target('No tenant ID or client ID is configured.');
        }

        $form = http_build_query(array(
            'grant_type' => 'client_credentials',
            'client_id' => (string) $this->config['client_id'],
            'client_secret' => (string) ($this->secrets['client_secret'] ?? ''),
            'scope' => substr($this->graphBase, 0, -strlen('/v1.0')) . '/.default'
        ));
        [$status, , $body] = $this->http->send(
            'POST',
            $this->loginHost . '/' . rawurlencode($tenant) . '/oauth2/v2.0/token',
            array('Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'),
            $form
        );
        $decoded = json_decode($body, true);

        if ($status >= 500 || $status === 429) {
            throw ConnectorError::retry('The Microsoft token endpoint answered HTTP ' . $status . '.');
        }
        if ($status !== 200 || !is_array($decoded) || !is_string($decoded['access_token'] ?? null)) {
            // error_description names the cause (AADSTS code) without repeating the secret
            $detail = is_array($decoded) ? (string) ($decoded['error_description'] ?? $decoded['error'] ?? '') : '';
            throw ConnectorError::target('The Microsoft token endpoint answered HTTP ' . $status
                . ($detail === '' ? ' without an access token.' : ': ' . mb_substr(strtok($detail, "\r\n"), 0, 300)));
        }

        $this->accessToken = $decoded['access_token'];
        return $this->accessToken;
    }

    /**
     * Turn a response that is not one of the expected statuses into the matching error.
     *
     * @param array{status: int, code: string, message: string, body: array<string,mixed>|null} $response
     * @param array<int,int> $expected
     */
    private function expect(array $response, array $expected = array(200)): void
    {
        if (in_array($response['status'], $expected, true)) {
            return;
        }

        $message = 'Microsoft Graph answered HTTP ' . $response['status']
            . ($response['code'] === '' ? '' : ' ' . $response['code'])
            . ($response['message'] === '' ? '' : ': ' . mb_substr($response['message'], 0, 300));
        throw match ($response['status']) {
            404 => ConnectorError::missing($message),
            409 => ConnectorError::conflict($message),
            default => ConnectorError::invalid($message)
        };
    }

    private static function uniqueName(GroupState $group): string
    {
        return self::UNIQUE_NAME_PREFIX . $group->key;
    }

    /**
     * A mailNickname from a name: ASCII letters, digits, "-", "_" and inner dots, at most 64
     * characters. A name without any of them gets a part of the key instead.
     */
    private static function mailNickname(string $name, string $key): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        $nickname = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $ascii === false ? '' : $ascii), '.-');
        $nickname = (string) preg_replace('/\.{2,}/', '.', $nickname);
        if ($nickname === '') {
            $nickname = 'admidio-' . substr(preg_replace('/[^A-Za-z0-9]/', '', $key) ?? '', 0, 12);
        }
        return rtrim(substr($nickname, 0, 64), '.-');
    }

    /**
     * An OData string literal for $filter.
     */
    private static function literal(string $value): string
    {
        return "'" . self::escape($value) . "'";
    }

    private static function escape(string $value): string
    {
        return str_replace("'", "''", $value);
    }

    /**
     * A password that fulfils Entra ID's complexity rules. Nobody knows it; the user sets a new one.
     */
    private static function randomPassword(): string
    {
        return 'Ad' . bin2hex(random_bytes(12)) . '!' . random_int(10, 99) . 'x';
    }
}
