<?php

// Read-only target and progress check for the terminal installer.
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';

use App\Support\DatabaseSafety;
use App\Support\LocalDatabaseInstanceIdentity;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class InstallTargetCheckException extends RuntimeException {}

try {
    $app->make(Kernel::class)->bootstrap();
    $connection = config('database.connections.mysql');
    $port = (string) $connection['port'];
    $url = parse_url((string) config('app.url'));
    $guard = app(DatabaseSafety::class);

    if (!$app->environment('local') || $app->configurationIsCached()
        || config('app.debug') || !config('local_safety.enabled') || !config('local_safety.block_external_requests')
        || config('local_safety.allowed_url_authorities') !== []
        || !config('db_safety.guard_destructive_commands') || !config('db_safety.require_recent_snapshot')
        || config('db_safety.allow_unguarded_destructive')
        || config('db_safety.snapshot.directory') !== base_path('DB_BACKUPS')
        || config('database.default') !== 'mysql' || $connection['host'] !== '127.0.0.1'
        || $connection['database'] !== 'rise_b1_candidate' || $connection['unix_socket'] || $connection['url']
        || !preg_match('/\A[1-9][0-9]{0,4}\z/', $port) || (int) $port > 65535
        || ($url['host'] ?? '') !== '127.0.0.1' || ($url['scheme'] ?? '') !== 'http' || empty($url['port'])
        || !$guard->canProbeRuntimeConnection()) {
        throw new InstallTargetCheckException('Local installation configuration could not be verified.');
    }

    $summary = $guard->summary('migrate');
    $problem = app(LocalDatabaseInstanceIdentity::class)->violation($summary, base_path());
    if ($problem !== null) {
        throw new InstallTargetCheckException($problem);
    }
    $runtime = $summary['runtime_connection'];
    if ($runtime['runtime_port'] !== $port || $runtime['pdo_transport'] !== 'tcp'
        || !str_contains(strtolower($runtime['runtime_version']), 'mariadb')) {
        throw new InstallTargetCheckException('The enrolled MariaDB TCP port does not match the local configuration.');
    }

    $expected = (require __DIR__.'/b1-boot-contract.php')['migration_names'];
    sort($expected);
    $state = 'blocked';
    if (DB::select('SHOW FULL TABLES') === []) {
        $state = 'empty';
    } elseif (Schema::hasTable('migrations') && Schema::hasTable('cms_users')
        && DB::table('migrations')->orderBy('migration')->pluck('migration')->all() === $expected) {
        $state = DB::table('cms_users')->exists() ? 'check_admin' : 'needs_admin';
    }

    echo json_encode([
        'state' => $state,
        'instance' => hash('sha256', json_encode([
            $runtime['runtime_datadir'], $runtime['runtime_server_id'], $port, $runtime['database'],
        ], JSON_THROW_ON_ERROR)),
        'port' => (int) $port,
        'username' => $connection['username'],
        'http_port' => $url['port'],
        'has_key' => trim((string) config('app.key')) !== '',
    ], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $exception) {
    $message = $exception instanceof InstallTargetCheckException
        ? $exception->getMessage()
        : 'Could not verify the enrolled database. Check the private credentials and local instance.';
    fwrite(STDERR, 'BLOCKED: '.$message."\n");
    exit(1);
}
