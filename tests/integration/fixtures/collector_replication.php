<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli' || !getenv('CACTI_TEST_DB_HOST')) {
	exit(1);
}

$root = dirname(__DIR__, 3);
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/database.php';
require_once $root . '/lib/poller.php';

foreach (['cacti_count', 'cacti_sizeof', 'cacti_object_hash', 'clean_up_lines', 'array_rekey'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

function check_result(mixed $expected, mixed $actual, string $label) : void {
	if ($actual !== $expected) {
		throw new RuntimeException($label . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
	}
}

function cacti_log(string $message, bool $output = false, string $facility = 'CMDPHP', mixed $level = '') : void {
	if ($facility === 'REPLICATE') {
		$GLOBALS['replication_messages'][] = $message;
	}
}

function cacti_debug_backtrace(...$args) : void {
	// The missing source table deliberately triggers the database error logger.
}

// A collector syncing its own ID uses its open local connection as the destination.
define('POLLER_ID', 2);
define('CACTI_WEB', false);

$database_hostname = getenv('CACTI_TEST_DB_HOST');
$database_port     = (int) getenv('CACTI_TEST_DB_PORT');
$user              = getenv('CACTI_TEST_DB_USER');
$password          = getenv('CACTI_TEST_DB_PASS');
$dsn               = "mysql:host=$database_hostname;port=$database_port;charset=utf8mb4";
$admin             = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$prefix            = 'cacti_replication_' . bin2hex(random_bytes(8));
$database_default  = $prefix . '_source';
$destination       = $prefix . '_collector';
$owned             = [];

try {
	foreach ([$database_default, $destination] as $name) {
		$admin->exec("CREATE DATABASE `$name`");
		$owned[] = $name;
	}

	$source          = new PDO("$dsn;dbname=$database_default", $user, $password);
	$local_db_cnn_id = new PDO("$dsn;dbname=$destination", $user, $password);

	$database_sessions["$database_hostname:$database_port:$database_default"] = $source;

	foreach ([$source, $local_db_cnn_id] as $connection) {
		foreach (['plugin_config', 'plugin_hooks', 'plugin_realms'] as $table) {
			$connection->exec("CREATE TABLE $table (id INT PRIMARY KEY) ENGINE=InnoDB");
		}
	}

	$source->exec('CREATE TABLE poller_item (poller_id INT, action INT)');
	$source->exec('CREATE TABLE poller (id INT, snmp INT, script INT, server INT)');
	$source->exec('INSERT INTO plugin_hooks VALUES (10), (20)');
	$source->exec('INSERT INTO plugin_realms VALUES (30)');
	$local_db_cnn_id->exec('INSERT INTO plugin_hooks VALUES (99)');

	$hooks = static fn () : array => array_map('intval', $local_db_cnn_id->query('SELECT id FROM plugin_hooks ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));

	$replication_messages = [];
	check_result(true, replicate_out(2, 'plugins'), 'Replication completed');
	check_result([10, 20], $hooks(), 'Populated source replaced collector hooks');

	$source->exec('DELETE FROM plugin_hooks');
	check_result(true, replicate_out(2, 'plugins'), 'Replication completed');
	check_result([], $hooks(), 'Empty source cleared collector hooks');
	check_result([], $replication_messages, 'Successful reads produced no warnings');

	$local_db_cnn_id->exec('INSERT INTO plugin_hooks VALUES (99)');
	$local_db_cnn_id->exec('DELETE FROM plugin_realms');
	$source->exec('DROP TABLE plugin_hooks');
	check_result(false, db_fetch_assoc('SELECT * FROM plugin_hooks', false), 'Missing source table returned a read error');
	check_result(true, replicate_out(2, 'plugins'), 'Replication completed');
	check_result([99], $hooks(), 'Failed read preserved collector hooks');
	check_result(30, (int) $local_db_cnn_id->query('SELECT id FROM plugin_realms')->fetchColumn(), 'Following table replicated');
	check_result(1, count(preg_grep('/WARNING:.*plugin_hooks.*2/', $replication_messages)), 'One warning named the table and collector');

	$source->exec('CREATE TABLE poller_command (id INT PRIMARY KEY, poller_id INT)');
	$source->exec('INSERT INTO poller_command VALUES (7, 2)');
	$local_db_cnn_id->exec('CREATE TABLE poller_command (id INT PRIMARY KEY, poller_id INT)');
	$local_db_cnn_id->exec('CREATE TABLE host_snmp_query (host_id INT, snmp_query_id INT)');
	$local_db_cnn_id->exec('INSERT INTO host_snmp_query VALUES (99, 1)');
	$local_db_cnn_id->exec('CREATE TABLE poller_reindex (host_id INT, data_query_id INT)');
	$local_db_cnn_id->exec('INSERT INTO poller_reindex VALUES (44, 1)');
	$source->exec('DROP TABLE poller_item');
	check_result(true, replicate_out(2, 'data'), 'Filtered replication continued after a failed read');
	check_result(99, (int) $local_db_cnn_id->query('SELECT host_id FROM host_snmp_query')->fetchColumn(), 'Failed filtered read preserved rows');
	check_result(7, (int) $local_db_cnn_id->query('SELECT id FROM poller_command')->fetchColumn(), 'Next filtered table replicated');
	check_result(44, (int) $local_db_cnn_id->query('SELECT host_id FROM poller_reindex')->fetchColumn(), 'Failed reindex read skipped stale-row deletion');

	$source->exec('CREATE TABLE host (id INT PRIMARY KEY, poller_id INT, deleted CHAR(2))');
	$source->exec("INSERT INTO host SELECT seq, 2, '' FROM seq_1_to_1002");
	$source->exec('CREATE TABLE host_snmp_query (host_id INT, snmp_query_id INT)');
	$source->exec('INSERT INTO host_snmp_query SELECT id, 1 FROM host');
	$source->exec('CREATE TABLE poller_reindex (host_id INT, data_query_id INT)');
	$source->exec('INSERT INTO poller_reindex VALUES (1, 1)');
	$local_db_cnn_id->exec('INSERT INTO poller_reindex VALUES (40404, 1)');
	$local_db_cnn_id->exec("CREATE TRIGGER reject_second_batch BEFORE INSERT ON host_snmp_query FOR EACH ROW
		BEGIN
			SET @fixture_written = COALESCE(@fixture_written, 0) + 1;
			IF @fixture_written > 1001 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rejected second batch'; END IF;
		END");
	check_result(true, replicate_out(2, 'data'), 'Partial table failure did not abort unrelated tables');
	check_result(1001, (int) $local_db_cnn_id->query('SELECT COUNT(*) FROM host_snmp_query')->fetchColumn(), 'First batch succeeded before the failure');
	check_result(1, (int) $local_db_cnn_id->query('SELECT COUNT(*) FROM poller_reindex WHERE host_id = 40404')->fetchColumn(), 'Partial host query write preserved dependent reindex data');

	$local_db_cnn_id->exec('DROP TRIGGER reject_second_batch');
	$local_db_cnn_id->exec("CREATE TRIGGER reject_reindex BEFORE INSERT ON poller_reindex FOR EACH ROW
		SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rejected reindex write'");
	check_result(true, replicate_out(2, 'data'), 'Dependent table write failure did not abort unrelated tables');
	check_result(1, (int) $local_db_cnn_id->query('SELECT COUNT(*) FROM poller_reindex WHERE host_id = 40404')->fetchColumn(), 'Failed reindex write preserved orphan rows');

	$local_db_cnn_id->exec('DROP TRIGGER reject_reindex');

	foreach ([$source, $local_db_cnn_id] as $connection) {
		$connection->exec('CREATE TABLE poller_item (id INT PRIMARY KEY, poller_id INT, action INT, last_updated TIMESTAMP)');
	}
	$source->exec("INSERT INTO poller_item VALUES (1,2,0,'2024-01-01 00:00:00')");
	$local_db_cnn_id->exec("INSERT INTO poller_item VALUES (2,2,0,'2025-01-01 00:00:00')");
	$local_db_cnn_id->exec("CREATE TRIGGER reject_item BEFORE INSERT ON poller_item FOR EACH ROW
		SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rejected item write'");
	check_result(true, replicate_out(2, 'data'), 'Healthy reindex data synchronized');
	check_result(0, (int) $local_db_cnn_id->query('SELECT COUNT(*) FROM poller_reindex WHERE host_id = 40404')->fetchColumn(), 'Successful source and dependent writes allowed orphan cleanup');
	check_result('2024-01-01 00:00:00', $source->query('SELECT last_updated FROM poller_item WHERE id = 1')->fetchColumn(), 'Failed poller_item write preserved the previous timestamp');

	// The rows were fetched, but source schema inspection fails before the write.
	$source->exec('CREATE TABLE schema_probe (id INT)');
	$source->exec('CREATE VIEW replication_view AS SELECT id FROM schema_probe');
	$source->exec('DROP TABLE schema_probe');
	$local_db_cnn_id->exec('CREATE TABLE replication_view (id INT)');
	$local_db_cnn_id->exec('INSERT INTO replication_view VALUES (42)');
	$rows = [['id' => 7]];
	replicate_out_table($local_db_cnn_id, $rows, 'replication_view', 2);
	check_result(42, (int) $local_db_cnn_id->query('SELECT id FROM replication_view')->fetchColumn(), 'Unreadable source columns preserved collector rows');

	// Both missing and differently shaped collector tables must still be synchronized.
	$source->exec('CREATE TABLE replication_target (id INT PRIMARY KEY, label VARCHAR(12))');
	$local_db_cnn_id->exec('CREATE TABLE replication_target (id INT PRIMARY KEY)');
	$rows = [['id' => 7, 'label' => 'new']];
	replicate_out_table($local_db_cnn_id, $rows, 'replication_target', 2);
	check_result('new', $local_db_cnn_id->query('SELECT label FROM replication_target WHERE id = 7')->fetchColumn(), 'Schema mismatch rebuilt the collector table');

	$source->exec('CREATE TABLE missing_target (id INT PRIMARY KEY)');
	$rows = [['id' => 8]];
	replicate_out_table($local_db_cnn_id, $rows, 'missing_target', 2);
	check_result(8, (int) $local_db_cnn_id->query('SELECT id FROM missing_target')->fetchColumn(), 'Missing populated table was created and filled');

	$source->exec('CREATE TABLE empty_target (id INT PRIMARY KEY)');
	$rows = [];
	replicate_out_table($local_db_cnn_id, $rows, 'empty_target', 2);
	check_result(0, (int) $local_db_cnn_id->query('SELECT COUNT(*) FROM empty_target')->fetchColumn(), 'Missing empty table was created');

	$failed = false;
	replicate_table_to_poller($local_db_cnn_id, $failed, 'missing_target');
	check_result(0, poller_push_table($local_db_cnn_id, $failed, 'missing_target'), 'Failed push read sent zero records');
	check_result(8, (int) $local_db_cnn_id->query('SELECT id FROM missing_target')->fetchColumn(), 'Failed push and upsert preserved collector rows');
} finally {
	foreach ($owned as $name) {
		$admin->exec("DROP DATABASE `$name`");
	}
}

print "Collector replication passed\n";
