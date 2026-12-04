<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\RemoteCollectorConnectionOptions;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'poller_connect_to_remote', __NAMESPACE__);

const POLLER_ID = 1;

function db_fetch_row_prepared(string $sql, array $params) : array {
	return $GLOBALS['collector_connection_options'] + [
		'dbhost'  => 'collector.test', 'dbuser' => 'collector', 'dbpass' => '', 'dbdefault' => 'cacti',
		'dbport'  => null, 'dbretries' => null, 'dbssl' => '', 'dbsslkey' => null, 'dbsslcert' => null,
		'dbsslca' => null, 'dbsslcapath' => null, 'dbsslverifyservercert' => 'on'
	];
}

function db_connect_real(string $host, string $user, string $pass, string $db, string $type, int $port, int $retries,
	bool $ssl, string $key, string $cert, string $ca, string $capath, bool $verify) : object {
	return (object) ['args' => func_get_args()];
}

test('collector connections use stored database settings and schema defaults for null values', function (array $options, array $expected) : void {
	$GLOBALS['collector_connection_options'] = $options;

	try {
		expect(poller_connect_to_remote(2)->args)->toBe(array_merge(['collector.test', 'collector', '', 'cacti', 'mysql'], $expected));
	} finally {
		unset($GLOBALS['collector_connection_options']);
	}
})->with([
	'nullable settings' => [[], [3306, 2, false, '', '', '', '', true]],
	'explicit settings' => [[
		'dbport'  => '3307', 'dbretries' => '0', 'dbssl' => 'on', 'dbsslkey' => 'key', 'dbsslcert' => 'cert',
		'dbsslca' => 'ca', 'dbsslcapath' => 'dir', 'dbsslverifyservercert' => ''
	], [3307, 0, true, 'key', 'cert', 'ca', 'dir', false]]
]);
