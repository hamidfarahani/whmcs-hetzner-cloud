<?php

declare(strict_types=1);

namespace HetznerCloud\Tests;

final class ProvisioningTest extends ModuleTestCase
{
    public function testCreateProvisionsAndStoresTheServer(): void
    {
        $this->http
            ->expect('GET', '/servers', 200, ['servers' => []])
            ->expect('POST', '/servers', 201, self::server('initializing') + self::action('running', [
                'root_password' => 'r00t-secret',
            ]))
            ->expect('GET', '/actions/99', 200, self::action());

        $result = hetznercloud_CreateAccount($this->params([
            'configoption4' => 'deploy, 1234',
            'configoption5' => "#cloud-config\nruncmd: []",
            'configoption6' => 'on',
        ]));

        self::assertSame('success', $result);
        self::assertSame('42', $this->properties->get('Hetzner Server ID'));
        self::assertSame('192.0.2.10', $this->properties->get('Dedicated IP'));
        self::assertSame('root', $this->properties->get('Username'));
        self::assertSame('r00t-secret', $this->properties->get('Password'));

        $body = $this->http->body('POST', '/servers');
        self::assertSame('web.example.com', $body['name']);
        self::assertSame('cax11', $body['server_type']);
        self::assertSame('fsn1', $body['location']);
        self::assertSame('ubuntu-24.04', $body['image']);
        self::assertSame(['deploy', 1234], $body['ssh_keys']);
        self::assertSame("#cloud-config\nruncmd: []", $body['user_data']);
        self::assertSame(['enable_ipv4' => false, 'enable_ipv6' => true], $body['public_net']);
        self::assertSame('s12', $body['labels']['whmcs-service']);
        self::assertSame('Bearer ' . self::TOKEN, $this->http->requests[0]['headers']['Authorization']);
    }

    public function testCreateUsesTheCustomersConfigurableOptions(): void
    {
        $this->http
            ->expect('GET', '/servers', 200, ['servers' => []])
            ->expect('POST', '/servers', 201, self::server() + self::action());

        self::assertSame('success', hetznercloud_CreateAccount($this->params([
            'configoptions' => ['Location' => 'hel1', 'Image' => 'debian-12', 'Server Type' => 'cax21'],
        ])));
        $body = $this->http->body('POST', '/servers');
        self::assertSame(['hel1', 'debian-12', 'cax21'], [$body['location'], $body['image'], $body['server_type']]);
    }

    public function testCreateReusesOrUploadsTheCustomersSshKey(): void
    {
        $this->http
            ->expect('GET', '/servers', 200, ['servers' => []])
            ->expect('GET', '/ssh_keys', 200, ['ssh_keys' => [['id' => 5, 'public_key' => 'ssh-ed25519 AAAAB other']]])
            ->expect('POST', '/ssh_keys', 201, ['ssh_key' => ['id' => 6]])
            ->expect('POST', '/servers', 201, self::server() + self::action('success', ['root_password' => null]));
        $params = $this->params(['customfields' => ['SSH Public Key' => 'ssh-ed25519 AAAA me@laptop']]);

        self::assertSame('success', hetznercloud_CreateAccount($params));
        self::assertSame([6], $this->http->body('POST', '/servers')['ssh_keys']);
        self::assertSame('', $this->properties->get('Password'));

        $this->setUp();
        $this->http
            ->expect('GET', '/servers', 200, ['servers' => []])
            ->expect('GET', '/ssh_keys', 200, ['ssh_keys' => [['id' => 5, 'public_key' => 'ssh-ed25519 AAAA other']]])
            ->expect('POST', '/servers', 201, self::server() + self::action());
        $params = $this->params(['customfields' => ['SSH Public Key' => 'ssh-ed25519 AAAA me@laptop']]);

        self::assertSame('success', hetznercloud_CreateAccount($params));
        self::assertSame([5], $this->http->body('POST', '/servers')['ssh_keys']);
    }

    public function testCreateReportsApiErrors(): void
    {
        $this->http
            ->expect('GET', '/servers', 200, ['servers' => []])
            ->expectError('POST', '/servers', 403, 'resource_limit_exceeded');

        self::assertStringContainsString('resource_limit_exceeded', hetznercloud_CreateAccount($this->params()));
        self::assertSame('', $this->properties->get('Hetzner Server ID'));
    }

    public function testCreateReportsAFailedActionButKeepsTheServerId(): void
    {
        $this->http
            ->expect('GET', '/servers', 200, ['servers' => []])
            ->expect('POST', '/servers', 201, self::server('initializing') + self::action('error'));

        self::assertStringContainsString('action_failed', hetznercloud_CreateAccount($this->params()));
        self::assertSame('42', $this->properties->get('Hetzner Server ID'));
    }

    public function testCreateIsNotRepeatedAfterATimeoutAndTheNextRunAdoptsTheServer(): void
    {
        $this->http
            ->expect('GET', '/servers', 200, ['servers' => []])
            ->expectTimeout('POST', '/servers');
        self::assertStringContainsString('Could not reach', hetznercloud_CreateAccount($this->params()));

        $this->http->expect('GET', '/servers', 200, ['servers' => [self::server()['server']]]);
        self::assertSame('success', hetznercloud_CreateAccount($this->params()));
        self::assertSame('42', $this->properties->get('Hetzner Server ID'));
    }

    public function testCreateRefusesWhenAServerIsAlreadyLinked(): void
    {
        $this->linkServer();
        $this->http->expect('GET', '/servers/42', 200, self::server());

        self::assertStringContainsString('already exists', hetznercloud_CreateAccount($this->params()));
    }

    public function testCreateMakesTheNameUniqueWhenTaken(): void
    {
        $this->http
            ->expect('GET', '/servers', 200, ['servers' => []])
            ->expectError('POST', '/servers', 409, 'uniqueness_error')
            ->expect('POST', '/servers', 201, self::server() + self::action());

        self::assertSame('success', hetznercloud_CreateAccount($this->params()));
        self::assertSame('web-s12.example.com', $this->http->requests[2]['body']['name']);
    }

    public function testCreateFallsBackToAGeneratedNameForInvalidDomains(): void
    {
        $this->http
            ->expect('GET', '/servers', 200, ['servers' => []])
            ->expect('POST', '/servers', 201, self::server() + self::action());

        hetznercloud_CreateAccount($this->params(['domain' => 'not a host!']));
        self::assertSame('whmcs-s12', $this->http->body('POST', '/servers')['name']);
    }

    public function testCreateWithoutATokenMakesNoRequest(): void
    {
        $result = hetznercloud_CreateAccount($this->params(['serverpassword' => '']));
        self::assertStringContainsString('No Hetzner API token', $result);
    }

    public function testSuspendPowersOff(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server())
            ->expect('POST', '/servers/42/actions/poweroff', 201, self::action('running'))
            ->expect('GET', '/actions/99', 200, self::action());

        self::assertSame('success', hetznercloud_SuspendAccount($this->params()));
    }

    public function testSuspendReportsApiErrors(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server())
            ->expectError('POST', '/servers/42/actions/poweroff', 500, 'server_error');

        self::assertStringContainsString('server_error', hetznercloud_SuspendAccount($this->params()));
    }

    public function testSuspendDoesNotClaimSuccessWhileTheActionIsStillRunning(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server())
            ->expect('POST', '/servers/42/actions/poweroff', 201, self::action('running'));
        for ($i = 0; $i < 27; $i++) {
            $this->http->expect('GET', '/actions/99', 200, self::action('running'));
        }

        self::assertStringContainsString('has not finished', hetznercloud_SuspendAccount($this->params()));
        self::assertGreaterThanOrEqual(60, $this->slept);
    }

    public function testUnsuspendPowersOn(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server('off'))
            ->expect('POST', '/servers/42/actions/poweron', 201, self::action());

        self::assertSame('success', hetznercloud_UnsuspendAccount($this->params()));
    }

    public function testUnsuspendReportsApiErrors(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server('off'))
            ->expect('POST', '/servers/42/actions/poweron', 201, self::action('error'));

        self::assertStringContainsString('action_failed', hetznercloud_UnsuspendAccount($this->params()));
    }

    public function testSuspendAndUnsuspendAreIdempotent(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server('off'))
            ->expect('GET', '/servers/42', 200, self::server('running'));

        self::assertSame('success', hetznercloud_SuspendAccount($this->params()));
        self::assertSame('success', hetznercloud_UnsuspendAccount($this->params()));
    }

    public function testTerminateDeletesServerThenVolumesAndIpv4(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server('running', ['volumes' => [31, 32]]))
            ->expect('DELETE', '/servers/42', 200, self::action('running'))
            ->expect('GET', '/actions/99', 200, self::action())
            ->expect('DELETE', '/volumes/31', 204, null)
            ->expect('DELETE', '/volumes/32', 204, null)
            ->expectError('DELETE', '/primary_ips/7', 404, 'not_found');

        self::assertSame('success', hetznercloud_TerminateAccount($this->params()));
        self::assertSame('', $this->properties->get('Hetzner Server ID'));
        self::assertSame('', $this->properties->get('Hetzner Module State'));
    }

    public function testTerminateCanBeRetriedAfterAPartialFailure(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server('running', ['volumes' => [31, 32]]))
            ->expect('DELETE', '/servers/42', 200, self::action())
            ->expectError('DELETE', '/volumes/31', 423, 'protected')
            ->expect('DELETE', '/volumes/32', 204, null)
            ->expectError('DELETE', '/primary_ips/7', 422, 'must_be_unassigned');

        $result = hetznercloud_TerminateAccount($this->params());
        self::assertStringContainsString('volume 31', $result);
        self::assertStringContainsString('primary IPv4 7', $result);

        $this->http
            ->expectError('GET', '/servers/42', 404, 'not_found')
            ->expect('DELETE', '/volumes/31', 204, null)
            ->expect('DELETE', '/primary_ips/7', 204, null);
        self::assertSame('success', hetznercloud_TerminateAccount($this->params()));
    }

    public function testTerminateKeepsEverythingWhenTheServerCannotBeDeleted(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server('running', ['volumes' => [31]]))
            ->expectError('DELETE', '/servers/42', 423, 'protected');

        self::assertStringContainsString('protected', hetznercloud_TerminateAccount($this->params()));
        self::assertSame('42', $this->properties->get('Hetzner Server ID'));
    }

    public function testTerminateNeverTouchesAServerOfAnotherService(): void
    {
        $this->linkServer();
        $this->http->expect('GET', '/servers/42', 200, self::server('running', ['labels' => ['whmcs-service' => 's13']]));

        self::assertStringContainsString('left untouched', hetznercloud_TerminateAccount($this->params()));
    }

    public function testTerminateWithoutALinkedServerIsAnError(): void
    {
        $this->http->expect('GET', '/servers', 200, ['servers' => []]);

        self::assertStringContainsString('No Hetzner server', hetznercloud_TerminateAccount($this->params()));
    }

    public function testChangePackageStopsRescalesAndRestarts(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server())
            ->expect('POST', '/servers/42/actions/shutdown', 201, self::action())
            ->expect('GET', '/servers/42', 200, self::server('stopping'))
            ->expect('GET', '/servers/42', 200, self::server('off'))
            ->expect('POST', '/servers/42/actions/change_type', 201, self::action('running'))
            ->expect('GET', '/actions/99', 200, self::action())
            ->expect('GET', '/servers/42', 200, self::server('off'))
            ->expect('POST', '/servers/42/actions/poweron', 201, self::action());

        self::assertSame('success', hetznercloud_ChangePackage($this->params(['configoption1' => 'cax21'])));
        self::assertSame(
            ['server_type' => 'cax21', 'upgrade_disk' => false],
            $this->http->body('POST', '/servers/42/actions/change_type')
        );
        self::assertSame('', $this->properties->get('Hetzner Module State'));
    }

    public function testChangePackageCutsPowerWhenShutdownIsIgnored(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server())
            ->expect('POST', '/servers/42/actions/shutdown', 201, self::action());
        for ($i = 0; $i < 10; $i++) {
            $this->http->expect('GET', '/servers/42', 200, self::server());
        }
        $this->http
            ->expect('POST', '/servers/42/actions/poweroff', 201, self::action())
            ->expect('POST', '/servers/42/actions/change_type', 201, self::action())
            ->expect('GET', '/servers/42', 200, self::server('running'));

        self::assertSame('success', hetznercloud_ChangePackage($this->params([
            'configoption1' => 'cax21',
            'configoption8' => 'on',
        ])));
        self::assertTrue($this->http->body('POST', '/servers/42/actions/change_type')['upgrade_disk']);
    }

    public function testChangePackageTurnsTheServerBackOnAfterAnApiError(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server())
            ->expect('POST', '/servers/42/actions/shutdown', 201, self::action())
            ->expect('GET', '/servers/42', 200, self::server('off'))
            ->expectError('POST', '/servers/42/actions/change_type', 422, 'invalid_server_type')
            ->expect('GET', '/servers/42', 200, self::server('off'))
            ->expect('POST', '/servers/42/actions/poweron', 201, self::action());

        $result = hetznercloud_ChangePackage($this->params(['configoption1' => 'cx23']));
        self::assertStringContainsString('invalid_server_type', $result);
    }

    public function testChangePackageRetryAfterATimeoutOnlyTurnsTheServerOn(): void
    {
        $this->linkServer();
        $this->properties->values['Hetzner Module State'] = '{"power_on":true}';
        $this->http
            ->expect('GET', '/servers/42', 200, self::server('off'))
            ->expect('GET', '/servers/42', 200, self::server('off'))
            ->expect('POST', '/servers/42/actions/poweron', 201, self::action());

        self::assertSame('success', hetznercloud_ChangePackage($this->params()));
        self::assertSame('', $this->properties->get('Hetzner Module State'));
    }

    public function testChangePackageLeavesASuspendedServerOff(): void
    {
        $this->linkServer();
        $this->http
            ->expect('GET', '/servers/42', 200, self::server('off'))
            ->expect('POST', '/servers/42/actions/change_type', 201, self::action())
            ->expect('GET', '/servers/42', 200, self::server('running'))
            ->expect('POST', '/servers/42/actions/poweroff', 201, self::action());

        self::assertSame('success', hetznercloud_ChangePackage($this->params(['configoption1' => 'cax21'])));
    }

    public function testChangePackageDoesNothingWhenTheTypeIsUnchanged(): void
    {
        $this->linkServer();
        $this->http->expect('GET', '/servers/42', 200, self::server());

        self::assertSame('success', hetznercloud_ChangePackage($this->params()));
    }
}
