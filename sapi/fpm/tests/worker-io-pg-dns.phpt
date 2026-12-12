--TEST--
FPM: worker mode - the name lookup inside libpq does not hold up other requests
--SKIPIF--
<?php
require __DIR__ . '/worker-io-pg.inc';
pgio_skipif();
if (!extension_loaded('pdo_pgsql')) die('skip pdo_pgsql required');
if (!trim((string) shell_exec('command -v cc 2>/dev/null'))) die('skip needs a C compiler for the resolver shim');
?>
--FILE--
<?php

require __DIR__ . '/worker-io-pg.inc';

/* libpq looks the host name up itself (getaddrinfo). The name "slow.pg.test" is
 * made to take 1.5 s by a preloaded getaddrinfo that then answers for the real server. */
$server = pgio_server();
$dir = sys_get_temp_dir() . '/worker-io-pg-dns-' . getmypid();
mkdir($dir);
file_put_contents("$dir/shim.c", sprintf(<<<'C'
#define _GNU_SOURCE
#include <dlfcn.h>
#include <netdb.h>
#include <string.h>
#include <unistd.h>
int getaddrinfo(const char *node, const char *service, const struct addrinfo *hints, struct addrinfo **res)
{
	static int (*real)(const char *, const char *, const struct addrinfo *, struct addrinfo **);
	if (!real) real = dlsym(RTLD_NEXT, "getaddrinfo");
	if (node && !strcmp(node, "slow.pg.test")) {
		usleep(1500000);
		node = "%s";
	}
	return real(node, service, hints, res);
}
C, $server['host']));
exec("cc -shared -fPIC -o $dir/shim.so $dir/shim.c -ldl 2>&1", $out, $rc);
if ($rc) {
    die("shim: " . implode("\n", $out) . "\n");
}
putenv("LD_PRELOAD=$dir/shim.so");

$slowDsn = "host=slow.pg.test port={$server['port']} dbname={$server['dbname']} user={$server['user']}";
$handler = <<<PHP
\$dsn = "$slowDsn";
\$pdoDsn = 'pgsql:' . str_replace(' ', ';', \$dsn);
switch (\$how) {
    case 'pg_connect':
        echo pg_fetch_result(pg_query(pg_connect(\$dsn), 'select 1'), 0, 0) == 1 ? '' : 'Error: query ';
        break;
    case 'pg_connect_poll':
        \$c = pg_connect(\$dsn, PGSQL_CONNECT_ASYNC | PGSQL_CONNECT_FORCE_NEW);
        while ((\$st = pg_connect_poll(\$c)) !== PGSQL_POLLING_OK) {
            if (\$st === PGSQL_POLLING_FAILED) {
                echo 'Error: poll failed ';
                break;
            }
            usleep(1000);
        }
        break;
    case 'pdo_connect':
        echo (new PDO(\$pdoDsn))->query('select 1')->fetchColumn() == 1 ? '' : 'Error: query ';
        break;
}
PHP;

pgio_run('worker-io-pg-dns', $handler, ['pg_connect', 'pg_connect_poll', 'pdo_connect']);

array_map('unlink', glob("$dir/*"));
rmdir($dir);

?>
Done
--EXPECT--
pg_connect: the quick request was served meanwhile: yes
pg_connect_poll: the quick request was served meanwhile: yes
pdo_connect: the quick request was served meanwhile: yes
Done
--CLEAN--
<?php
require_once __DIR__ . "/tester.inc";
FPM\Tester::clean();
?>
