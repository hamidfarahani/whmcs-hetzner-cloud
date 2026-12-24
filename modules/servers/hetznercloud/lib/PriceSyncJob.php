<?php

declare(strict_types=1);

namespace HetznerCloud;

use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

/** Runs price sync inside WHMCS, configured by pricing.php in the module directory. */
final class PriceSyncJob
{
    private const LAST_ALERT = 'HetznerCloudLastPriceAlert';

    /** @return array{enabled: bool, margin: float, max_change: float, include_vat: bool} */
    public static function config(string $file): array
    {
        $config = is_file($file) ? require $file : [];
        if (!is_array($config)) {
            throw new ModuleException('pricing.php must return an array.');
        }
        foreach (['margin', 'max_change'] as $key) {
            if (isset($config[$key]) && !is_numeric($config[$key])) {
                throw new ModuleException("pricing.php: \"$key\" must be a number.");
            }
        }

        return [
            'enabled' => ($config['enabled'] ?? false) === true,
            'margin' => (float) ($config['margin'] ?? 10),
            'max_change' => (float) ($config['max_change'] ?? 25),
            'include_vat' => ($config['include_vat'] ?? false) === true,
        ];
    }

    /** Called by the WHMCS daily cron. Never throws, so it cannot stop other daily tasks. */
    public static function daily(): void
    {
        try {
            $config = self::config(dirname(__DIR__) . '/pricing.php');
            if (!$config['enabled']) {
                return;
            }
            $report = self::run($config, true);
        } catch (\Throwable $e) {
            $report = ['changes' => [], 'alerts' => [
                'Prices were not updated: ' . Module::fail('priceSync', [], $e),
            ]];
        }
        try {
            foreach ($report['changes'] as $change) {
                logActivity('Hetzner price sync: ' . $change);
            }
            self::alert($report['alerts']);
        } catch (\Throwable $e) {
            Module::fail('priceSyncReport', [], $e);
        }
    }

    /**
     * @param array{margin: float, max_change: float, include_vat: bool} $config
     *
     * @return array{changes: array<int, string>, alerts: array<int, string>}
     */
    public static function run(array $config, bool $apply): array
    {
        $sync = new PriceSync(
            Module::api(['serverpassword' => self::token()]),
            new WhmcsPriceStore(),
            $config['margin'],
            $config['max_change'],
            $config['include_vat']
        );

        return $sync->run($apply);
    }

    /** Prices are the same for every token, so the default server is enough. */
    private static function token(): string
    {
        $server = Capsule::table('tblservers')
            ->where('type', Module::NAME)
            ->where('disabled', 0)
            ->orderBy('active', 'desc')
            ->first();
        if ($server === null) {
            throw new ModuleException('Add a Hetzner Cloud server in WHMCS first.');
        }

        return html_entity_decode((string) decrypt($server->password), ENT_QUOTES);
    }

    /** @param array<int, string> $alerts */
    private static function alert(array $alerts): void
    {
        $text = implode("\n", $alerts);
        // The same problem is reported once, not every day.
        if ($text === '' || sha1($text) === (string) Setting::getValue(self::LAST_ALERT)) {
            if ($text === '') {
                Setting::setValue(self::LAST_ALERT, '');
            }

            return;
        }
        logActivity('Hetzner price sync needs attention: ' . str_replace("\n", ' ', $text));
        $result = localAPI('SendAdminEmail', [
            'customsubject' => 'Hetzner price sync needs attention',
            'custommessage' => nl2br(htmlspecialchars($text)),
            'type' => 'system',
        ]);
        if (($result['result'] ?? '') === 'success') {
            Setting::setValue(self::LAST_ALERT, sha1($text));
        }
    }
}
