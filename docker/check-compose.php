<?php

declare(strict_types=1);

/**
 * Fails when the development setup could reach a real service, or when live mode could start by accident.
 * Run it with `php docker/check-compose.php`. It needs Docker Compose, but starts no container.
 */

// The rules of docker-compose.yml. backend/app/Support/ServiceMode.php checks the same settings again inside the app.
const MOCK_ENVIRONMENT = [
    'SERVICE_MODE' => 'mock',
    'APP_CONFIG_CACHE' => '/tmp/mock-config.php',
    'BAKONG_DRIVER' => 'mock',
    'BAKONG_MOCK_PAID' => 'false',
    'SUPPLIER_DRIVER' => 'mock',
    'ROBLOX_SUPPLIER_DRIVER' => 'mock',
    'ROBLOX_PIN_DRIVER' => 'mock',
    'ROBLOX_PIN_SUPPLIER' => 'stock',
    'MLBB_LOOKUP_DRIVER' => 'mock',
    'FREE_FIRE_LOOKUP_DRIVER' => 'mock',
    'ROBLOX_LOOKUP_DRIVER' => 'mock',
    'TOPIX_ALLOW_MOCK_PAYMENTS' => 'false',
    'TG_DRIVER' => 'log',
    'DB_HOST' => 'mysql',
    'DB_DATABASE' => 'topupkh_mock',
    'REDIS_HOST' => 'redis',
];

const APP_SERVICES = ['php', 'queue', 'scheduler'];

const NETWORKS = [
    'nginx' => ['app', 'edge'],
    'php' => ['app'],
    'queue' => ['app'],
    'scheduler' => ['app'],
    'mysql' => ['app'],
    'redis' => ['app'],
    'node' => ['app'],
    'composer-install' => ['setup'],
    'npm-install' => ['setup'],
];

/**
 * @param  array{mock: array, live: array, mockText: string, liveStartsAlone: bool, example: string}  $setup
 * @return list<string>
 */
function problems(array $setup): array
{
    ['mock' => $mock, 'live' => $live] = $setup;
    $problems = [];
    $check = function (bool $isFine, string $problem) use (&$problems): void {
        if (! $isFine) {
            $problems[] = $problem;
        }
    };

    $check(! str_contains($setup['mockText'], '${'), 'mock: a value comes from the shell');
    $check(! str_contains($setup['mockText'], 'env_file'), 'mock: env_file is used');

    foreach ($mock['services'] as $name => $service) {
        $networks = array_keys($service['networks'] ?? []);
        sort($networks);
        $check($networks === (NETWORKS[$name] ?? null), "mock: {$name} is new or has other networks");
        $check(! isset($service['network_mode']), "mock: {$name} has a network_mode");

        $check(
            $networks !== ['setup'] || ($service['profiles'] ?? []) === ['setup'],
            "mock: {$name} starts without its name",
        );

        $targets = array_column($service['volumes'] ?? [], 'source', 'target');

        if (isset($targets['/var/www/backend'])) {
            $check(
                str_ends_with(strtr($targets['/var/www/backend/.env'] ?? '', '\\', '/'), '/backend/.env.example'),
                "mock: {$name} can read backend/.env",
            );
        }
        foreach ($service['environment'] ?? [] as $key => $value) {
            $check(
                ! preg_match('/(TOKEN|SECRET|SECRET_KEY|API_KEY|CHAT_ID)$/', $key) || (string) $value === '',
                "mock: {$name} has a value for {$key}",
            );
        }
    }

    foreach (APP_SERVICES as $name) {
        $environment = $mock['services'][$name]['environment'] ?? [];

        foreach (MOCK_ENVIRONMENT as $key => $value) {
            $check(($environment[$key] ?? null) === $value, "mock: {$name} needs {$key}={$value}");
        }
    }

    $check(($mock['networks']['app']['internal'] ?? false) === true, 'mock: the network "app" is not internal');
    $check(
        str_starts_with(end($mock['services']['nginx']['command']) ?: '', 'ip route del default && ! ip route | grep -q default && exec '),
        'mock: nginx keeps its way to the internet',
    );

    $nginx = $mock['services']['nginx'];
    $check(
        ($nginx['cap_drop'] ?? []) === ['ALL']
            && ($nginx['cap_add'] ?? []) === ['NET_ADMIN', 'SETGID', 'SETUID']
            && ($nginx['security_opt'] ?? []) === ['no-new-privileges:true'],
        'mock: nginx has other rights',
    );

    foreach ([...APP_SERVICES, 'node'] as $name) {
        $check(
            str_contains(implode(' ', $mock['services'][$name]['entrypoint'] ?? []), '/proc/net/route'),
            "mock: {$name} does not check its network",
        );
    }
    foreach ($mock['services'] as $name => $service) {
        $check(! ($service['privileged'] ?? false), "mock: {$name} is privileged");
        $check($name === 'nginx' || ! isset($service['cap_add']), "mock: {$name} has extra rights");
    }
    foreach (['app', 'edge'] as $network) {
        $check(($mock['networks'][$network]['enable_ipv6'] ?? null) === false, "mock: the network \"{$network}\" can have IPv6");
    }

    foreach (['mock' => $mock, 'live' => $live] as $mode => $config) {
        foreach ($config['services'] as $name => $service) {
            foreach ($service['ports'] ?? [] as $port) {
                $check(($port['host_ip'] ?? '') === '127.0.0.1', "{$mode}: {$name}:{$port['published']} is open to the network");
            }
        }
    }

    $check($mock['name'] !== $live['name'], 'mock and live have the same project name');
    $check(
        array_intersect(array_column($mock['volumes'], 'name'), array_column($live['volumes'], 'name')) === [],
        'mock and live share a volume',
    );
    $check(! $setup['liveStartsAlone'], 'live: it starts without SERVICE_MODE');

    foreach (APP_SERVICES as $name) {
        $check(($live['services'][$name]['environment']['SERVICE_MODE'] ?? null) === 'live', "live: {$name} gets no SERVICE_MODE");
    }

    // The containers of mock mode see this file as their .env.
    foreach (['APP_ENV' => 'local', 'SERVICE_MODE' => 'mock', 'BAKONG_MOCK_PAID' => 'false', 'TG_DRIVER' => 'log'] as $key => $value) {
        $check(preg_match("/^{$key}={$value}\\s*$/m", $setup['example']) === 1, ".env.example: it needs {$key}={$value}");
    }

    return $problems;
}

/**
 * Break one rule after the other. A check that no longer notices one of them must fail too.
 *
 * @return list<string> the unsafe changes that were not noticed
 */
function missedChanges(array $setup): array
{
    $changes = [
        'real payment driver' => fn (array &$s) => $s['mock']['services']['php']['environment']['BAKONG_DRIVER'] = 'anajakpay',
        'real supplier in the queue only' => fn (array &$s) => $s['mock']['services']['queue']['environment']['SUPPLIER_DRIVER'] = 'topix',
        'real Robux supplier' => fn (array &$s) => $s['mock']['services']['queue']['environment']['ROBLOX_SUPPLIER_DRIVER'] = 'limblox',
        'real Telegram' => fn (array &$s) => $s['mock']['services']['scheduler']['environment']['TG_DRIVER'] = 'real',
        'mock payments at the real Topix' => fn (array &$s) => $s['mock']['services']['queue']['environment']['TOPIX_ALLOW_MOCK_PAYMENTS'] = 'true',
        'payments without a click' => fn (array &$s) => $s['mock']['services']['scheduler']['environment']['BAKONG_MOCK_PAID'] = 'true',
        'missing mode' => function (array &$s): void {
            unset($s['mock']['services']['queue']['environment']['SERVICE_MODE']);
        },
        'live mode in the default file' => fn (array &$s) => $s['mock']['services']['php']['environment']['SERVICE_MODE'] = 'live',
        'database of live mode' => fn (array &$s) => $s['mock']['services']['php']['environment']['DB_DATABASE'] = 'topupkh',
        'a key' => fn (array &$s) => $s['mock']['services']['php']['environment']['TOPIX_API_KEY'] = 'x',
        'the real .env' => function (array &$s): void {
            $volumes = &$s['mock']['services']['queue']['volumes'];
            $volumes = array_values(array_filter($volumes, fn (array $v): bool => $v['target'] !== '/var/www/backend/.env'));
        },
        'value from the shell' => fn (array &$s) => $s['mockText'] .= '${BAKONG_DRIVER}',
        'env_file' => fn (array &$s) => $s['mockText'] .= 'env_file: ../backend/.env',
        'internet for app' => fn (array &$s) => $s['mock']['networks']['app']['internal'] = false,
        'internet for nginx' => fn (array &$s) => $s['mock']['services']['nginx']['command'] = ['nginx'],
        'more rights for nginx' => fn (array &$s) => $s['mock']['services']['nginx']['cap_add'][] = 'SYS_ADMIN',
        'privileged container' => fn (array &$s) => $s['mock']['services']['php']['privileged'] = true,
        'queue without the network check' => function (array &$s): void {
            unset($s['mock']['services']['queue']['entrypoint']);
        },
        'IPv6 for nginx' => fn (array &$s) => $s['mock']['networks']['edge']['enable_ipv6'] = true,
        'second network of the queue' => fn (array &$s) => $s['mock']['services']['queue']['networks']['setup'] = null,
        'network of the host' => fn (array &$s) => $s['mock']['services']['php']['network_mode'] = 'host',
        'new service with the default network' => fn (array &$s) => $s['mock']['services']['extra'] = ['networks' => ['default' => null]],
        'install service that always starts' => fn (array &$s) => $s['mock']['services']['npm-install']['profiles'] = [],
        'open port in mock mode' => fn (array &$s) => $s['mock']['services']['nginx']['ports'][1]['host_ip'] = '0.0.0.0',
        'open port in live mode' => function (array &$s): void {
            unset($s['live']['services']['node']['ports'][0]['host_ip']);
        },
        'shared volume' => fn (array &$s) => $s['mock']['volumes']['mock_mysql_data']['name'] = 'docker_mysql_data',
        'same project' => fn (array &$s) => $s['mock']['name'] = 'docker',
        'live without a choice' => fn (array &$s) => $s['liveStartsAlone'] = true,
        'example file with live mode' => fn (array &$s) => $s['example'] = str_replace('SERVICE_MODE=mock', 'SERVICE_MODE=live', $s['example']),
    ];
    $missed = [];

    foreach ($changes as $name => $change) {
        $copy = $setup;
        $change($copy);

        if (problems($copy) === []) {
            $missed[] = "the check does not notice: {$name}";
        }
    }

    return $missed;
}

/**
 * @return array<string, mixed>|null null when Compose refuses the file
 */
function compose(string $file, string $mode): ?array
{
    putenv($mode === '' ? 'SERVICE_MODE' : "SERVICE_MODE={$mode}");
    $command = sprintf('docker compose -f %s --profile "*" config --format json', escapeshellarg(__DIR__."/{$file}"));
    exec($mode === '' ? $command.' 2>&1' : $command, $output, $exitCode);

    return $exitCode === 0 ? json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR) : null;
}

$setup = [
    'mock' => compose('docker-compose.yml', 'live') ?? exit(1),
    'live' => compose('docker-compose.live.yml', 'live') ?? exit(1),
    'liveStartsAlone' => compose('docker-compose.live.yml', '') !== null,
    'mockText' => file_get_contents(__DIR__.'/docker-compose.yml'),
    'example' => file_get_contents(__DIR__.'/../backend/.env.example'),
];
$problems = [...problems($setup), ...missedChanges($setup)];

foreach ($problems as $problem) {
    echo "::error::{$problem}\n";
}

echo $problems === [] ? "The development setup is safe.\n" : count($problems)." problems found.\n";
exit($problems === [] ? 0 : 1);
