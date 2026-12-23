<?php

declare(strict_types=1);

namespace HetznerCloud\Tests;

final class ClientAreaTest extends ModuleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->linkServer();
    }

    public function testOverviewShowsSpecsAndTraffic(): void
    {
        $this->http->expect('GET', '/servers/42', 200, self::server('running', ['name' => '<script>x</script>']));

        $html = $this->render(hetznercloud_ClientArea($this->params()));

        self::assertStringContainsString('2 vCPU, 4 GB RAM, 40 GB disk', $html);
        self::assertStringContainsString('192.0.2.10', $html);
        self::assertStringContainsString('1 TB of 20 TB included (5%)', $html);
        self::assertStringContainsString('value="clientReboot"', $html);
        self::assertStringNotContainsString('value="clientPowerOn"', $html);
        self::assertStringNotContainsString('<script>x', $html);
    }

    public function testOverviewOffersPowerOnWhenOff(): void
    {
        $this->http->expect('GET', '/servers/42', 200, self::server('off'));
        $html = $this->render(hetznercloud_ClientArea($this->params()));

        self::assertStringContainsString('value="clientPowerOn"', $html);
        self::assertStringNotContainsString('value="clientPowerOff"', $html);
    }

    public function testOverviewHidesApiDetailsFromCustomers(): void
    {
        $this->http->expectError('GET', '/servers/42', 401, 'unauthorized');
        $html = $this->render(hetznercloud_ClientArea($this->params()));

        self::assertStringContainsString('alert', $html);
        self::assertStringNotContainsString('unauthorized', $html);
    }

    /** @dataProvider powerFunctions */
    public function testPowerActions(string $function, string $action): void
    {
        $this->submit();
        $this->http->expect('POST', '/servers/42/actions/' . $action, 201, self::action());

        self::assertSame('success', $function($this->params()));
    }

    /** @return array<string, array{string, string}> */
    public static function powerFunctions(): array
    {
        return [
            'on' => ['hetznercloud_clientPowerOn', 'poweron'],
            'off' => ['hetznercloud_clientPowerOff', 'poweroff'],
            'reboot' => ['hetznercloud_clientReboot', 'reboot'],
            'shutdown' => ['hetznercloud_clientShutdown', 'shutdown'],
        ];
    }

    /** @dataProvider allFunctions */
    public function testSuspendedCustomersCannotDoAnything(string $function): void
    {
        $this->serviceStatus = 'Suspended';
        $this->submit();

        self::assertStringContainsString('while the service is active', $function($this->params()));
    }

    /** @dataProvider allFunctions */
    public function testForgedRequestsAreRejected(string $function): void
    {
        $this->submit();
        $_POST['hetznercloud_token'] = 'guess';
        self::assertStringContainsString('expired', $function($this->params()));

        $this->submit();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::assertStringContainsString('expired', $function($this->params()));
    }

    /** @return array<int, array{string}> */
    public static function allFunctions(): array
    {
        return array_map(
            static fn (string $name) => ['hetznercloud_' . $name],
            array_values(hetznercloud_ClientAreaAllowedFunctions())
        );
    }

    public function testBusyServerGetsAFriendlyMessage(): void
    {
        $this->submit();
        for ($i = 0; $i < 3; $i++) {
            $this->http->expectError('POST', '/servers/42/actions/reboot', 423, 'locked');
        }

        self::assertStringContainsString('busy', hetznercloud_clientReboot($this->params()));
    }

    public function testResetPasswordShowsAndStoresThePassword(): void
    {
        $this->submit();
        $this->http->expect('POST', '/servers/42/actions/reset_password', 201, self::action('success', [
            'root_password' => 'r00t-secret',
        ]));

        self::assertStringContainsString('r00t-secret', $this->render(hetznercloud_clientResetPassword($this->params())));
        self::assertSame('r00t-secret', $this->properties->get('Password'));
    }

    public function testAFailedResetKeepsTheOldPassword(): void
    {
        $this->submit();
        $this->properties->values['Password'] = 'old';
        $this->http->expect('POST', '/servers/42/actions/reset_password', 201, self::action('error', [
            'root_password' => 'r00t-secret',
        ]));

        self::assertIsString(hetznercloud_clientResetPassword($this->params()));
        self::assertSame('old', $this->properties->get('Password'));
    }

    public function testRebuildOffersOnlyImagesThatFit(): void
    {
        $this->submit();
        $this->expectImages();

        $page = hetznercloud_clientRebuild($this->params());
        self::assertSame(['debian-12' => 'Debian 12'], $page['vars']['images']);
        self::assertSame('arm', $this->http->requests[1]['query']['architecture']);
        self::assertStringContainsString('<option value="debian-12">Debian 12</option>', $this->render($page));
    }

    public function testRebuildReinstallsTheChosenImage(): void
    {
        $this->submit(['image' => 'debian-12', 'confirm' => '1']);
        $this->expectImages();
        $this->http->expect('POST', '/servers/42/actions/rebuild', 201, self::action('success', [
            'root_password' => null,
        ]));

        $html = $this->render(hetznercloud_clientRebuild($this->params()));
        self::assertStringContainsString('being reinstalled', $html);
        self::assertStringContainsString('SSH key', $html);
        self::assertSame(['image' => 'debian-12'], $this->http->body('POST', '/servers/42/actions/rebuild'));
    }

    public function testRebuildRejectsUnlistedImagesAndMissingConfirmation(): void
    {
        $this->submit(['image' => '900', 'confirm' => '1']);
        $this->expectImages();
        self::assertStringContainsString('listed', hetznercloud_clientRebuild($this->params()));

        $this->submit(['image' => 'debian-12']);
        $this->expectImages();
        self::assertStringContainsString('erased', hetznercloud_clientRebuild($this->params()));
    }

    public function testConsoleShowsTheVncAddress(): void
    {
        $this->submit();
        $this->http->expect('POST', '/servers/42/actions/request_console', 201, self::action('success', [
            'wss_url' => 'wss://console.example/?token=abc',
            'password' => 'vnc-secret',
        ]));

        $page = hetznercloud_clientConsole($this->params());
        $page['vars']['hasNoVnc'] = false;
        self::assertStringContainsString('<code>wss://console.example/?token=abc</code>', $this->render($page));

        $page['vars']['hasNoVnc'] = true;
        $html = $this->render($page);
        self::assertStringContainsString('data-password="vnc-secret"', $html);
        self::assertStringContainsString("import RFB from './modules/servers/hetznercloud/novnc/core/rfb.js'", $html);
    }

    /** @param array<string, string> $fields */
    private function submit(array $fields = []): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION['hetznercloud_token'] = 'valid';
        $_POST = $fields + ['hetznercloud_token' => 'valid'];
    }

    private function expectImages(): void
    {
        $image = ['architecture' => 'arm', 'deprecation' => null, 'disk_size' => 5];
        $this->http
            ->expect('GET', '/servers/42', 200, self::server())
            ->expect('GET', '/images', 200, ['images' => [
                $image + ['name' => 'debian-12', 'description' => 'Debian 12'],
                ['disk_size' => 80] + $image + ['name' => 'big', 'description' => 'Too big'],
            ]])
            ->expect('GET', '/images', 200, ['images' => []]);
    }

    /** @param array<string, mixed>|string $page */
    private function render(array|string $page): string
    {
        self::assertIsArray($page);
        $smarty = new \Smarty();
        $smarty->setTemplateDir(__DIR__ . '/../modules/servers/hetznercloud');
        $smarty->setCompileDir(sys_get_temp_dir() . '/whmcs-hetzner-cloud-templates');
        $smarty->assign($page['vars']);

        return $smarty->fetch($page['templatefile'] . '.tpl');
    }
}
