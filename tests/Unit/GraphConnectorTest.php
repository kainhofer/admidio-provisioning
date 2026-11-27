<?php
namespace AdmidioPlugin\Provisioning\Tests\Unit;

use Admidio\Tests\Support\AdmidioTestCase;
use AdmidioPlugin\Provisioning\Connector\Account;
use AdmidioPlugin\Provisioning\Connector\ConnectorError;
use AdmidioPlugin\Provisioning\Connector\Graph\GraphConnector;
use AdmidioPlugin\Provisioning\Connector\GroupState;

require_once dirname(__DIR__) . '/Support/autoload.php';

/**
 * The Microsoft Graph requests of the Graph connector, against a fake transport that records them
 * and answers from prepared responses. The first request of every connector fetches the token.
 */
final class GraphConnectorTest extends AdmidioTestCase
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0/';

    /** @var array<int,array{method: string, url: string, headers: array<int,string>, body: ?string}> */
    private array $requests = array();
    /** @var array<int,array{0:int, 1:array, 2:string}> */
    private array $responses = array();

    private function connector(array $config = array()): GraphConnector
    {
        $this->responses = array_merge(array(self::json(200, array('access_token' => 'token-1', 'expires_in' => 3599))), $this->responses);
        return new GraphConnector(
            $config + array('tenant_id' => 'tenant-1', 'client_id' => 'client-1', 'upn_domain' => 'example.org'),
            array('client_secret' => 'secret-1'),
            false,
            function (string $method, string $url, array $headers, ?string $body): array {
                $this->requests[] = array('method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body);
                return array_shift($this->responses) ?? array(204, array(), '');
            }
        );
    }

    private static function json(int $status, array $body): array
    {
        return array($status, array(), json_encode($body));
    }

    private function respond(int $status, array $body = array()): void
    {
        $this->responses[] = self::json($status, $body);
    }

    private function graphError(int $status, string $code, string $message): void
    {
        $this->respond($status, array('error' => array('code' => $code, 'message' => $message)));
    }

    /**
     * @return array<string,mixed>
     */
    private function body(int $index): array
    {
        return json_decode((string) $this->requests[$index]['body'], true);
    }

    private function account(bool $active = true): Account
    {
        return new Account('uuid-1', 'jdoe', 'jdoe@private.example', $active, array(
            'givenName' => 'Jane',
            'surname' => 'Doe',
            'displayName' => 'Jane Doe',
            'otherMails' => 'jdoe@private.example'
        ));
    }

    public function testTheTokenIsFetchedOnceWithClientCredentials(): void
    {
        $this->respond(200, array('value' => array()));
        $this->respond(200, array('value' => array()));
        $connector = $this->connector();
        $connector->findAccount($this->account());
        $connector->findAccount($this->account());

        $this->assertSame('https://login.microsoftonline.com/tenant-1/oauth2/v2.0/token', $this->requests[0]['url']);
        parse_str((string) $this->requests[0]['body'], $form);
        $this->assertSame('client_credentials', $form['grant_type']);
        $this->assertSame('https://graph.microsoft.com/.default', $form['scope']);
        $this->assertCount(3, $this->requests);
        $this->assertContains('Authorization: Bearer token-1', $this->requests[2]['headers']);
    }

    public function testNationalCloudsUseTheirOwnHosts(): void
    {
        $this->respond(200, array('value' => array()));
        $this->connector(array('cloud' => GraphConnector::CLOUD_USGOV))->findAccount($this->account());

        $this->assertStringStartsWith('https://login.microsoftonline.us/', $this->requests[0]['url']);
        $this->assertStringStartsWith('https://graph.microsoft.us/v1.0/users?', $this->requests[1]['url']);
    }

    public function testRefusedCredentialsPauseTheTarget(): void
    {
        $this->responses[] = self::json(401, array('error' => 'invalid_client', 'error_description' => "AADSTS7000215: Invalid client secret.\r\nTrace ID: x"));
        $connector = new GraphConnector(array('tenant_id' => 't', 'client_id' => 'c', 'upn_domain' => 'example.org'), array(), false,
            fn (): array => array_shift($this->responses));

        try {
            $connector->findAccount($this->account());
            $this->fail('No error');
        } catch (ConnectorError $error) {
            $this->assertSame(ConnectorError::TARGET, $error->kind);
            $this->assertStringContainsString('AADSTS7000215', $error->getMessage());
            $this->assertStringNotContainsString('Trace ID', $error->getMessage());
        }
    }

    public function testAnAccountIsFoundByItsUserPrincipalName(): void
    {
        $this->respond(200, array('value' => array(array('id' => 'u-1', 'userPrincipalName' => 'jdoe@example.org'))));

        $this->assertSame('u-1', $this->connector()->findAccount($this->account()));
        $this->assertStringContainsString(rawurlencode("userPrincipalName eq 'jdoe@example.org'"), $this->requests[1]['url']);
    }

    public function testWithAKeyAttributeAccountsAreFoundByTheAdmidioId(): void
    {
        $this->respond(200, array('value' => array(array('id' => 'u-1'))));

        $this->assertSame('u-1', $this->connector(array('key_attribute' => 15))->findAccount($this->account()));
        $this->assertStringContainsString(rawurlencode("onPremisesExtensionAttributes/extensionAttribute15 eq 'uuid-1'"), $this->requests[1]['url']);
        $this->assertStringContainsString('%24count=true', $this->requests[1]['url']);
        $this->assertContains('ConsistencyLevel: eventual', $this->requests[1]['headers']);
    }

    public function testAnAccountOfSomebodyElseIsNotTakenOver(): void
    {
        $this->respond(200, array('value' => array()));
        $this->respond(200, array('value' => array(array('id' => 'u-2',
            'onPremisesExtensionAttributes' => array('extensionAttribute15' => 'uuid-2')))));

        $this->expectException(ConnectorError::class);
        $this->connector(array('key_attribute' => 15))->findAccount($this->account());
    }

    public function testCreateSendsAUserWithARandomPasswordToChange(): void
    {
        $this->respond(201, array('id' => 'u-1'));

        $this->assertSame('u-1', $this->connector(array('key_attribute' => 3))->createAccount($this->account()));

        $body = $this->body(1);
        $this->assertSame('POST', $this->requests[1]['method']);
        $this->assertSame(self::GRAPH . 'users', $this->requests[1]['url']);
        $this->assertSame('jdoe@example.org', $body['userPrincipalName']);
        $this->assertSame('jdoe', $body['mailNickname']);
        $this->assertTrue($body['accountEnabled']);
        $this->assertSame(array('jdoe@private.example'), $body['otherMails']);
        $this->assertSame(array('extensionAttribute3' => 'uuid-1'), $body['onPremisesExtensionAttributes']);
        $this->assertTrue($body['passwordProfile']['forceChangePasswordNextSignIn']);
        $this->assertGreaterThanOrEqual(16, strlen($body['passwordProfile']['password']));
    }

    public function testAnAccountNameWithoutDomainNeedsAConfiguredDomain(): void
    {
        try {
            $this->connector(array('upn_domain' => ''))->createAccount($this->account());
            $this->fail('No error');
        } catch (ConnectorError $error) {
            $this->assertSame(ConnectorError::INVALID, $error->kind);
        }
    }

    public function testDeactivationBlocksTheSignIn(): void
    {
        $this->connector()->deactivateAccount('u-1', $this->account());

        $this->assertSame('PATCH', $this->requests[1]['method']);
        $this->assertSame(self::GRAPH . 'users/u-1', $this->requests[1]['url']);
        $this->assertSame(array('accountEnabled' => false), $this->body(1));
    }

    public function testDeletingAMissingUserIsNoError(): void
    {
        $this->graphError(404, 'Request_ResourceNotFound', 'Resource does not exist.');

        $this->connector()->deleteAccount('u-1');
        $this->assertSame('DELETE', $this->requests[1]['method']);
    }

    public function testGroupsAreFoundByTheirUniqueName(): void
    {
        $this->respond(200, array('id' => 'g-1'));

        $this->assertSame('g-1', $this->connector()->findGroup(new GroupState('pvg-1', 'Board')));
        $this->assertStringStartsWith(self::GRAPH . "groups(uniqueName='admidio-pvg-1')", $this->requests[1]['url']);
    }

    public function testAGroupOfSomebodyElseIsNotTakenOver(): void
    {
        $this->graphError(404, 'Request_ResourceNotFound', 'Resource does not exist.');
        $this->respond(200, array('value' => array(array('id' => 'g-2', 'uniqueName' => 'other-system-7'))));

        $this->expectException(ConnectorError::class);
        $this->connector()->findGroup(new GroupState('pvg-1', 'Board'));
    }

    public function testCreatedGroupsCarryTheKeyAndTheChosenType(): void
    {
        $this->respond(201, array('id' => 'g-1'));
        $this->assertSame('g-1', $this->connector(array('group_type' => GraphConnector::GROUP_M365))
            ->createGroup(new GroupState('pvg-1', 'Vorstand & Beirat')));

        $body = $this->body(1);
        $this->assertSame('admidio-pvg-1', $body['uniqueName']);
        $this->assertSame('Vorstand-Beirat', $body['mailNickname']);
        $this->assertSame(array('Unified'), $body['groupTypes']);
        $this->assertTrue($body['mailEnabled']);
    }

    public function testMembersAreAddedInPortionsOfTwenty(): void
    {
        $add = array_map(static fn (int $i): string => 'u-' . $i, range(1, 25));
        $this->connector()->changeMembers('g-1', new GroupState('pvg-1', 'Board'), $add, array('u-99'));

        $this->assertCount(4, $this->requests);
        $this->assertCount(20, $this->body(1)['members@odata.bind']);
        $this->assertSame(self::GRAPH . 'directoryObjects/u-21', $this->body(2)['members@odata.bind'][0]);
        $this->assertSame('DELETE', $this->requests[3]['method']);
        $this->assertSame(self::GRAPH . 'groups/g-1/members/u-99/$ref', $this->requests[3]['url']);
    }

    public function testExistingMembersMakeTheConnectorAddOneByOne(): void
    {
        $this->graphError(400, 'Request_BadRequest', "One or more added object references already exist for the following modified properties: 'members'.");
        $this->graphError(400, 'Request_BadRequest', "One or more added object references already exist for the following modified properties: 'members'.");
        $this->respond(204);

        $this->connector()->changeMembers('g-1', new GroupState('pvg-1', 'Board'), array('u-1', 'u-2'), array());

        $this->assertCount(4, $this->requests);
        $this->assertSame(self::GRAPH . 'groups/g-1/members/$ref', $this->requests[3]['url']);
        $this->assertSame(array('@odata.id' => self::GRAPH . 'directoryObjects/u-2'), $this->body(3));
    }

    public function testAMemberUnknownSoFarIsRetried(): void
    {
        $this->graphError(404, 'Request_ResourceNotFound', 'Resource u-1 does not exist.');

        try {
            $this->connector()->changeMembers('g-1', new GroupState('pvg-1', 'Board'), array('u-1'), array());
            $this->fail('No error');
        } catch (ConnectorError $error) {
            $this->assertSame(ConnectorError::RETRY, $error->kind);
        }
    }

    public function testGroupMembersAreReadAcrossPages(): void
    {
        $this->respond(200, array('value' => array(array('id' => 'u-1')),
            '@odata.nextLink' => self::GRAPH . 'groups/g-1/members/microsoft.graph.user?$skiptoken=abc'));
        $this->respond(200, array('value' => array(array('id' => 'u-2'))));

        $this->assertSame(array('u-1', 'u-2'), $this->connector()->readGroupMembers('g-1'));
        $this->assertSame(self::GRAPH . 'groups/g-1/members/microsoft.graph.user?$skiptoken=abc', $this->requests[2]['url']);
    }

    public function testAPagingLinkToAnotherHostIsNotFollowed(): void
    {
        $this->respond(200, array('value' => array(), '@odata.nextLink' => 'https://evil.example/v1.0/next'));

        $this->expectException(ConnectorError::class);
        $this->connector()->readGroupMembers('g-1');
    }

    public function testAMissingPermissionPausesTheTarget(): void
    {
        $this->graphError(403, 'Authorization_RequestDenied', 'Insufficient privileges to complete the operation.');

        try {
            $this->connector()->deleteGroup('g-1');
            $this->fail('No error');
        } catch (ConnectorError $error) {
            $this->assertSame(ConnectorError::TARGET, $error->kind);
            $this->assertStringContainsString('Group.ReadWrite.All', $error->getMessage());
        }
    }

    public function testVerificationComparesTheSignInState(): void
    {
        $this->respond(200, array('id' => 'u-1', 'accountEnabled' => false));
        $this->graphError(404, 'Request_ResourceNotFound', 'Resource does not exist.');
        $connector = $this->connector();

        $this->assertTrue($connector->verifyAccount('u-1', $this->account(false)));
        $this->assertFalse($connector->verifyAccount('u-1', $this->account()));
    }
}
