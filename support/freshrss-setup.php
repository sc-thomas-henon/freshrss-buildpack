<?php
declare(strict_types=1);

/**
 * Boot-time FreshRSS installer driven by environment variables.
 *
 * Ships with the freshrss-buildpack and is invoked from
 * .profile.d/20-freshrss.sh when FRESHRSS_AUTOINSTALL=1 and data/config.php
 * does not exist yet (always the case on an ephemeral container filesystem).
 *
 * The system configuration is written to data/config.custom.php and applied by
 * FreshRSS's own cli/do-install.php, which also initialises the database.
 * The default user is then created with cli/create-user.php when a password is
 * provided; on subsequent boots this fails with "user already exists", which is
 * expected and harmless.

$fail = static function (string $message): void {
	fwrite(STDERR, 'freshrss-setup: ' . $message . "\n");
	exit(1);
};

$var = static function (string $name, ?string $default = null): ?string {
	$value = getenv($name);
	if ($value === false || $value === '') {
		return $default;
	}
	return $value;
};

$targetDir = $var('FRESHRSS_TARGET_DIR', 'FreshRSS');
$freshrssDir = ($var('HOME') ?? getcwd()) . '/' . $targetDir;
$dataDir = $freshrssDir . '/data';

if (!is_dir($dataDir) && !mkdir($dataDir, 0775, true)) {
	$fail('cannot create data directory: ' . $dataDir);
}

if (file_exists($dataDir . '/config.php')) {
	// Already installed in this container.
	exit(0);
}

$defaultUser = $var('FRESHRSS_DEFAULT_USER');
if ($defaultUser === null) {
	$fail('FRESHRSS_DEFAULT_USER is required when FRESHRSS_AUTOINSTALL=1');
}

$dbUrl = $var('FRESHRSS_DB_URL') ?? $var('DATABASE_URL');
if ($dbUrl === null) {
	$dbUrl = getenv('SCALINGO_POSTGRESQL_URL') ?: getenv('SCALINGO_MYSQL_URL') ?: '';
}
if ($dbUrl === '') {
	$fail('no database URL found: set FRESHRSS_DB_URL, DATABASE_URL, SCALINGO_POSTGRESQL_URL or SCALINGO_MYSQL_URL');
}

$url = parse_url($dbUrl);
if ($url === false || !isset($url['scheme'], $url['host'])) {
	$fail('cannot parse database URL');
}

switch ($url['scheme']) {
	case 'pgsql':
	case 'postgres':
	case 'postgresql':
		$dbType = 'pgsql';
		break;
	case 'mysql':
	case 'mysql2':
	case 'mysqli':
		$dbType = 'mysql';
		break;
	default:
		$fail('unsupported database scheme: ' . $url['scheme'] . ' (expected pgsql or mysql)');
}

$host = rawurldecode($url['host'] ?? '');
if (($url['port'] ?? '') !== '') {
	// FreshRSS has no dedicated port setting: the port is appended to the host.
	$host .= ':' . $url['port'];
}

$config = [
	'db' => [
		'type' => $dbType,
		'host' => $host,
		'user' => rawurldecode($url['user'] ?? ''),
		'password' => rawurldecode($url['pass'] ?? ''),
		'base' => rawurldecode(ltrim($url['path'] ?? '', '/')),
		'prefix' => $var('FRESHRSS_DB_PREFIX', 'freshrss_'),
	],
];

$baseUrl = $var('FRESHRSS_BASE_URL');
if ($baseUrl !== null) {
	$config['base_url'] = $baseUrl;
}

$customConfig = "<?php\n return " . var_export($config, true) . ";\n";
if (file_put_contents($dataDir . '/config.custom.php', $customConfig) === false) {
	$fail('cannot write data/config.custom.php');
}

$phpBinary = PHP_BINARY !== '' ? PHP_BINARY : 'php';

$run = static function (array $command) use ($phpBinary): int {
	// Arguments are passed as an array, so secrets never reach a shell.
	$command[0] = $phpBinary;
	$process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
	if (!is_resource($process)) {
		fwrite(STDERR, "freshrss-setup: cannot spawn process\n");
		return 1;
	}
	return proc_close($process);
};

chdir($freshrssDir);

$install = ['php', 'cli/do-install.php', '--default-user', $defaultUser];
$install[] = '--environment';
$install[] = $var('FRESHRSS_ENV', 'production');
if ($baseUrl !== null) {
	$install[] = '--base-url';
	$install[] = $baseUrl;
}
$language = $var('FRESHRSS_LANGUAGE');
if ($language !== null) {
	$install[] = '--language';
	$install[] = $language;
}
$title = $var('FRESHRSS_TITLE');
if ($title !== null) {
	$install[] = '--title';
	$install[] = $title;
}
$install[] = '--auth-type';
$install[] = $var('FRESHRSS_AUTH_TYPE', 'form');
if ($var('FRESHRSS_API_ENABLED') === 'true') {
	$install[] = '--api-enabled';
	$install[] = 'true';
}
if ($var('FRESHRSS_ALLOW_ANONYMOUS') === 'true') {
	$install[] = '--allow-anonymous';
	$install[] = 'true';
}
if ($var('FRESHRSS_ALLOW_ROBOTS') === 'true') {
	$install[] = '--allow-robots';
	$install[] = 'true';
}

$exitCode = $run($install);
if ($exitCode !== 0) {
	$fail('cli/do-install.php exited with code ' . $exitCode);
}
echo "freshrss-setup: FreshRSS installed\n";

$password = $var('FRESHRSS_DEFAULT_USER_PASSWORD');
if ($password !== null) {
	$createUser = ['php', 'cli/create-user.php', '--user', $defaultUser, '--password', $password];
	$apiPassword = $var('FRESHRSS_DEFAULT_USER_API_PASSWORD');
	if ($apiPassword !== null) {
		$createUser[] = '--api-password';
		$createUser[] = $apiPassword;
	}
	if ($language !== null) {
		$createUser[] = '--language';
		$createUser[] = $language;
	}
	$email = $var('FRESHRSS_DEFAULT_USER_EMAIL');
	if ($email !== null) {
		$createUser[] = '--email';
		$createUser[] = $email;
	}
	if ($var('FRESHRSS_DEFAULT_USER_NO_DEFAULT_FEEDS') === 'true') {
		$createUser[] = '--no-default-feeds';
	}
	$exitCode = $run($createUser);
	if ($exitCode !== 0) {
		// Most likely the user already exists in the database: the local
		// filesystem is ephemeral but the database is persistent.
		echo 'freshrss-setup: cli/create-user.php exited with code ' . $exitCode
			. " (user probably already exists)\n";
	}
}
