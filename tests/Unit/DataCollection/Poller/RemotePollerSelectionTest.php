<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 4) . '/lib/poller.php';

test('collector lookups skip empty selections and accept numeric IDs as lists or CSV', function (string $lookup) : void {
	global $database_sessions, $database_hostname, $database_port, $database_default, $database_total_queries;

	$sessions = $database_sessions;
	$queries  = $database_total_queries;
	$db       = new PDO('sqlite::memory:');
	$db->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, poller_id INTEGER)');
	$db->exec('INSERT INTO host VALUES (10, 1), (20, 2), (30, 3)');

	foreach (['graph_local', 'data_local'] as $table) {
		$db->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, host_id INTEGER)");
		$db->exec("INSERT INTO $table VALUES (10, 10), (20, 20), (30, 30)");
	}

	try {
		$database_sessions["$database_hostname:$database_port:$database_default"] = $db;
		expect($lookup([]))->toBe([])
			->and($database_total_queries)->toBe($queries);

		foreach ([[10, 20, 20, 30], '10, 20, 30'] as $ids) {
			$result = $lookup($ids);
			ksort($result);
			expect($result)->toBe([2 => 2, 3 => 3]);
		}

		expect($lookup(20))->toBe([2 => 2])
			->and($lookup('20.9'))->toBe([])
			->and($lookup('20.0'))->toBe([2 => 2]);

		$ids      = array_fill(0, 10000, 20);
		$ids[]    = '30.0';
		$ids[]    = '10.9';
		$result   = $lookup($ids);
		ksort($result);
		expect($result)->toBe([2 => 2, 3 => 3]);
	} finally {
		$database_sessions      = $sessions;
		$database_total_queries = $queries;
	}
})->with(['get_remote_poller_ids_from_graphs', 'get_remote_poller_ids_from_data_sources', 'get_remote_poller_ids_from_devices']);
