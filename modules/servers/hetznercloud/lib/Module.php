<?php

declare(strict_types=1);

namespace HetznerCloud;

/** Connects the WHMCS module functions to the classes in this directory. */
final class Module
{
    public const NAME = 'hetznercloud';

    /** @var (callable(): Transport)|null replaced in tests */
    public static $transportFactory = null;

    /** @var (callable(int): mixed)|null replaced in tests */
    public static $sleep = null;

    /** @param array<string, mixed> $params */
    public static function api(array $params): HetznerClient
    {
        return new HetznerClient(
            self::$transportFactory !== null ? (self::$transportFactory)() : new CurlTransport(),
            trim((string) ($params['serverpassword'] ?? '')),
            self::$sleep ?? 'sleep',
            static function (string $action, mixed $request, mixed $response, mixed $processed, array $secrets): void {
                logModuleCall(self::NAME, $action, $request, $response, $processed, $secrets);
            }
        );
    }

    /** @param array<string, mixed> $params */
    public static function provisioner(array $params): Provisioner
    {
        return new Provisioner(self::api($params), new Service($params), self::instance());
    }

    /**
     * Runs a command in the form WHMCS expects: "success" or an error message.
     *
     * @param array<string, mixed> $params
     * @param callable(Provisioner): mixed $command
     */
    public static function run(string $name, array $params, callable $command): string
    {
        // Waiting for a Hetzner action can outlast the default web request limit.
        if (function_exists('set_time_limit')) {
            @set_time_limit(900);
        }
        try {
            $command(self::provisioner($params));

            return 'success';
        } catch (\Throwable $e) {
            return self::fail($name, $params, $e);
        }
    }

    /** @param array<string, mixed> $params */
    public static function fail(string $name, array $params, \Throwable $e): string
    {
        logModuleCall(
            self::NAME,
            $name,
            ['serviceid' => $params['serviceid'] ?? null],
            get_class($e) . ': ' . $e->getMessage(),
            '',
            [(string) ($params['serverpassword'] ?? '')]
        );

        return $e instanceof ModuleException
            ? $e->getMessage()
            : 'Unexpected module error. See the WHMCS Module Log for details.';
    }

    /** Distinguishes WHMCS installations that share one Hetzner project. */
    private static function instance(): string
    {
        $url = class_exists('\WHMCS\Config\Setting')
            ? (string) \WHMCS\Config\Setting::getValue('SystemURL')
            : '';

        return substr(sha1($url), 0, 12);
    }
}
