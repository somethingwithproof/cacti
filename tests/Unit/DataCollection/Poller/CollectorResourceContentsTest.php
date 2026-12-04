<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\CollectorResourceContents;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

define(__NAMESPACE__ . '\\CACTI_PATH_BASE', sys_get_temp_dir());

foreach (['should_ignore_from_replication', 'resource_cache_out', 'cache_in_path', 'update_db_from_path', 'poller_cache_resource_file'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', $function, __NAMESPACE__);
}

function read_config_option(string $name) : string {
	return $GLOBALS['resource_settings'][$name] ?? '';
}

function md5sum_path(string $path, bool $recursive) : string {
	return md5('directory');
}

function db_fetch_assoc_prepared(string $sql, array $params) : array {
	return $GLOBALS['resource_entries'];
}

function db_fetch_cell_prepared(string $sql, array $params) : string|false {
	return str_contains($sql, 'SELECT contents') ? $GLOBALS['resource_payloads'][$params[0]] : false;
}

function set_config_option(string $name, string $value) : void {
	$GLOBALS['resource_settings'][$name] = $value;
}

function file_get_contents(string $path) : string|false {
	if ($path === ($GLOBALS['resource_read_failure'] ?? null)) {
		return false;
	}

	if ($path === ($GLOBALS['resource_changed_before_read'] ?? null)) {
		file_put_contents($path, 'new version');
	}

	return \file_get_contents($path);
}

function sql_save(array $row, string $table) : int {
	$GLOBALS['resource_saved'][$row['path']] = $row;

	return 1;
}

function cacti_log(string $message) : void {
}

test('collector keeps existing files after failed reads or invalid contents and still installs valid empty files', function () : void {
	$directory = 'cacti-resource-' . bin2hex(random_bytes(8));
	$path      = CACTI_PATH_BASE . '/' . $directory;
	mkdir($path);

	$payloads = [1 => false, 2 => '#invalid', 3 => '', 4 => base64_encode('updated'), 5 => ''];

	try {
		$hashes                       = [1 => md5('first'), 2 => md5('second'), 3 => md5(''), 4 => md5('updated'), 5 => md5('nonempty')];
		$GLOBALS['resource_entries']  = [];
		$GLOBALS['resource_payloads'] = $payloads;

		foreach (array_keys($payloads) as $id) {
			file_put_contents("$path/$id.txt", 'previous');
			$GLOBALS['resource_entries'][] = [
				'id' => $id, 'path' => "$directory/$id.txt", 'md5sum' => $hashes[$id], 'attributes' => 0
			];
		}

		resource_cache_out('scripts', ['path' => $path, 'recursive' => false]);
		expect(file_get_contents("$path/1.txt"))->toBe('previous')
			->and(file_get_contents("$path/2.txt"))->toBe('previous')
			->and(file_get_contents("$path/3.txt"))->toBe('')
			->and(file_get_contents("$path/4.txt"))->toBe('updated')
			->and(file_get_contents("$path/5.txt"))->toBe('previous');
	} finally {
		unset($GLOBALS['resource_entries'], $GLOBALS['resource_payloads']);

		foreach (array_keys($payloads) as $id) {
			if (file_exists("$path/$id.txt")) {
				unlink("$path/$id.txt");
			}
		}
		rmdir($path);
	}
});

test('cache-in retries failed resource reads and publishes the digest of the bytes it read', function (bool $directory_scan) : void {
	$directory = 'cacti-source-' . bin2hex(random_bytes(8));
	$path      = CACTI_PATH_BASE . '/' . $directory;
	mkdir($path);
	$file = "$path/resource.txt";

	try {
		file_put_contents($file, 'initial version');
		$GLOBALS['resource_read_failure'] = $file;
		$GLOBALS['resource_settings']     = [];
		$GLOBALS['resource_saved']        = [];

		cache_in_path($directory_scan ? $path : $file, 'scripts');
		expect($GLOBALS['resource_saved'])->toBe([])
			->and($GLOBALS['resource_settings'])->toBe([]);

		unset($GLOBALS['resource_read_failure']);
		$GLOBALS['resource_changed_before_read'] = $file;
		cache_in_path($directory_scan ? $path : $file, 'scripts');
		$saved = $GLOBALS['resource_saved']["$directory/resource.txt"];
		expect(base64_decode($saved['contents'], true))->toBe('new version')
			->and($saved['md5sum'])->toBe(md5('new version'));
	} finally {
		unset($GLOBALS['resource_settings'], $GLOBALS['resource_saved'], $GLOBALS['resource_read_failure'], $GLOBALS['resource_changed_before_read']);
		unlink($file);
		rmdir($path);
	}
})->with(['single file' => false, 'directory' => true]);
