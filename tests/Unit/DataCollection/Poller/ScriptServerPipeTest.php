<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 4) . '/lib/poller.php';

test('a script server response is preserved and a missing response becomes unknown', function (string $reply, bool $close_pipe, string $expected) : void {
	$process = proc_open([PHP_BINARY, '-r', 'if (fgets(STDIN) !== false) { echo $argv[1]; }', $reply], [
		0 => ['pipe', 'r'],
		1 => ['pipe', 'w']
	], $pipes);

	try {
		if ($close_pipe) {
			fclose($pipes[1]);
		}

		expect(exec_poll_php('poll', true, $pipes, $process))->toBe($expected);
	} finally {
		foreach ($pipes as $pipe) {
			if (is_resource($pipe)) {
				fclose($pipe);
			}
		}

		proc_close($process);
	}
})->with([
	'zero reading'    => ["0\n", false, "0\n"],
	'server error'    => ["ERROR\n", false, 'U'],
	'end of stream'   => ['', false, 'U'],
	'closed response' => ['', true, 'U']
]);
