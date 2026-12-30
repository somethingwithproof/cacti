<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */


beforeEach(function (): void {
	rest_api_test_reset();

	$GLOBALS['rest_api_test_settings']['api_enabled'] = 'on';
});

/**
 * An enabled subscription as rest_api_subscriptions_live() reads it.
 *
 * @param array<string,mixed> $with Values to change.
 *
 * @return array<string,mixed>
 */
function rest_api_test_subscription(array $with = []) : array {
	return $with + [
		'id'            => 3,
		'user_id'       => 1,
		'key_id'        => 9,
		'revision'      => 5,
		'name'          => 'ci',
		'url'           => 'https://hooks.example.com/cacti',
		'events'        => 'device.status_changed',
		'secret'        => rest_api_webhook_seal('whsec_test'),
		'enabled'       => 'on',
		'failures'      => 0,
		'failing_since' => null,
		'found_key'     => 9,
		'scopes'        => '*',
		'revoked'       => '',
		'expires'       => null,
		'grace_until'   => null,
		'user_enabled'  => 'on',
		'locked'        => '',
		'blocked'       => null,
	];
}

/**
 * Answer the queries of an event run: the subscriptions once, then devices.
 *
 * @param array<int,array<string,mixed>> $subscriptions Rows.
 * @param array<int,array<string,mixed>> $changes       Rows of the state comparison.
 * @param array<int,array<string,mixed>> $visible       Rows of the resource query.
 * @param mixed                          $baseline      The baseline marker.
 *
 * @return void
 */
function rest_api_test_event_db(array $subscriptions, array $changes = [], array $visible = [], mixed $baseline = 'on') : void {
	$GLOBALS['rest_api_test_db']['cell']  = fn (string $sql): mixed => str_contains($sql, 'rest_api_event_state') ? $baseline : false;
	$GLOBALS['rest_api_test_db']['assoc'] = function (string $sql) use ($subscriptions, $changes, $visible): array {
		if (str_contains($sql, 'FROM rest_api_subscriptions')) {
			return $subscriptions;
		}

		if (str_contains($sql, 'AS previous')) {
			return $changes;
		}

		return str_contains($sql, 'FROM host AS h') ? $visible : [];
	};
}

/**
 * Statements that contain a text.
 *
 * @param string $needle Text.
 *
 * @return array<int,array{0:string,1:array<int,mixed>}>
 */
function rest_api_test_statements(string $needle) : array {
	return array_values(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => str_contains($q[0], $needle)));
}

/**
 * The reason a call is refused with, or ''.
 *
 * @param callable $fn Call.
 *
 * @return string
 */
function rest_api_test_refusal(callable $fn) : string {
	try {
		$fn();
	} catch (Rest_Api_Error $e) {
		return $e->reason;
	}

	return '';
}

describe('webhook addresses', function () {
	it('takes only https addresses without credentials unless http is allowed', function () {
		expect(rest_api_webhook_url_error('https://hooks.example.com/a?b=1'))->toBe('');

		foreach (['', 'hooks.example.com', 'ftp://hooks.example.com/', 'https:///x', 'https://user:pw@hooks.example.com/', "https://hooks.example.com/a\r\nX: y", 'https://hooks.example.com/#part', 'http://hooks.example.com/'] as $url) {
			expect(rest_api_webhook_url_error($url))->not->toBe('');
		}

		$GLOBALS['rest_api_test_settings']['rest_api_webhook_allow_http'] = 'on';

		expect(rest_api_webhook_url_error('http://hooks.example.com/'))->toBe('');
		expect(rest_api_webhook_url_error('ftp://hooks.example.com/'))->not->toBe('');
	});

	it('refuses a private address unless private networks are allowed, and link-local ones always', function () {
		expect(rest_api_webhook_url_error('https://10.0.0.5/'))->not->toBe('');
		expect(rest_api_webhook_url_error('https://[::1]/'))->not->toBe('');

		$GLOBALS['rest_api_test_settings']['rest_api_webhook_private_network'] = 'on';

		expect(rest_api_webhook_url_error('https://10.0.0.5/'))->toBe('');
		expect(rest_api_webhook_url_error('https://[::1]/'))->toBe('');
		expect(rest_api_webhook_url_error('https://169.254.169.254/'))->not->toBe('');
	});
});

describe('subscriptions', function () {
	beforeEach(function () : void {
		$GLOBALS['rest_api_test_db']['row'] = ['key_id' => 9, 'secret' => rest_api_webhook_seal('whsec_test')];
	});

	$ctx = ['user_id' => 1, 'key_id' => 9, 'scopes' => '*', 'username' => 'admin'];

	it('are for administrators, and never show the signing key', function () {
		$res = rest_api_resource('subscriptions');

		expect($res['realm'])->toBe(['rest_api_admin.php']);
		expect(rest_api_write_definition($res)['realm'])->toBe(['rest_api_admin.php']);
		expect(implode(' ', array_column($res['fields'], 'sql')))->not->toContain('s.secret');
		expect(rest_api_build_where($res, [], ['filter' => null], 7)[0])->toContain('s.user_id = 7');
	});

	it('keeps the signing key encrypted and returns it once', function () use ($ctx) {
		$GLOBALS['rest_api_test_insert_id'] = 3;

		$out = rest_api_subscription_create_api(['display_name' => 'ci', 'url' => 'https://hooks.example.com/', 'events' => 'operation.finished, device.status_changed', 'enabled' => true], $ctx);
		$row = rest_api_test_statements('INSERT INTO rest_api_subscriptions')[0][1];

		expect($out['id'])->toBe(3);
		expect($out['extra']['signing_key'])->toMatch('/^whsec_[A-Za-z0-9_-]{43}$/');
		expect($row)->toContain(1, 9, 'ci', 'https://hooks.example.com/', 'device.status_changed,operation.finished');
		expect($row)->not->toContain($out['extra']['signing_key']);
		expect(rest_api_webhook_open($row[5]))->toBe($out['extra']['signing_key']);
		// or every response would lose it
		expect(rest_api_response_body($out['extra']))->toContain('signingKey');
	});

	it('refuses unknown events, events the key may not read, and more than the limit', function () use ($ctx) {
		$create = fn (string $events, string $scopes = '*'): string => rest_api_test_refusal(fn () => rest_api_subscription_create_api(['display_name' => 'ci', 'url' => 'https://hooks.example.com/', 'events' => $events, 'enabled' => true], ['scopes' => $scopes] + $ctx));

		expect($create('device.exploded'))->toBe('INVALID_VALUE');
		expect($create(' , '))->toBe('INVALID_VALUE');
		expect($create('threshold.state_changed'))->toBe('EVENT_UNAVAILABLE');
		expect($create('device.status_changed', 'subscriptions'))->toBe('SCOPE_ESCALATION');
		expect($create('device.status_changed', 'subscriptions,devices'))->toBe('');

		$GLOBALS['rest_api_test_db']['cell'] = fn (string $sql): mixed => str_contains($sql, 'COUNT(*)') ? REST_API_SUBSCRIPTION_LIMIT : false;

		expect($create('device.status_changed'))->toBe('SUBSCRIPTION_LIMIT_REACHED');
	});

	it('belongs to the key that changed it last, which must be able to read its events', function () use ($ctx) {
		$current = ['url' => 'https://hooks.example.com/', 'events' => 'device.status_changed', 'enabled' => true];

		// or a key for subscriptions only could send another key's events to its own address
		expect(rest_api_test_refusal(fn () => rest_api_subscription_update_api(3, ['url' => 'https://other.example.com/'], $current, ['scopes' => 'subscriptions'] + $ctx)))->toBe('SCOPE_ESCALATION');
		expect(rest_api_test_statements('UPDATE rest_api_subscriptions'))->toBe([]);

		rest_api_subscription_update_api(3, ['url' => 'https://other.example.com/'], $current, ['key_id' => 12] + $ctx);

		[$sql, $params] = rest_api_test_statements('UPDATE rest_api_subscriptions')[0];

		expect($sql)->toContain('key_id = ?')->toContain('failures = 0')->toContain('failing_since = NULL')->toContain('next_attempt = NULL')->toContain('AND user_id = ?');
		expect($params)->toContain(12, 'https://other.example.com/');
	});

	it('changes nothing but the name when it is renamed', function () use ($ctx) {
		$current = ['url' => 'https://hooks.example.com/', 'events' => 'device.status_changed', 'enabled' => true, 'display_name' => 'ci'];

		// by a key that cannot read the events, and with an address the settings no longer allow
		rest_api_subscription_update_api(3, ['display_name' => 'on call'], ['url' => 'http://hooks.example.com/'] + $current, ['scopes' => 'subscriptions'] + $ctx);

		$made = rest_api_test_statements('rest_api_subscriptions');

		// not whether it is on: Cacti may have switched it off in the meantime
		expect($made)->toHaveCount(1);
		expect($made[0][0])->toContain('SET name = ?')->not->toContain('enabled')->not->toContain('failures')->not->toContain('disabled_reason');
		expect($made[0][1])->toBe(['on call', 3, 1]);
		expect(rest_api_test_statements('DELETE FROM rest_api_deliveries'))->toBe([]);
	});

	it('can be tried again with the same retry key when it was refused before anything changed', function () use ($ctx) {
		$values  = ['display_name' => 'ci', 'url' => 'https://hooks.example.com/', 'events' => 'device.status_changed', 'enabled' => true];
		$current = ['url' => 'https://other.example.com/'] + $values;

		foreach ([true, false] as $refused) {
			$GLOBALS['rest_api_test_db']['cell'] = $refused ? 7 : false;

			foreach ([fn () => rest_api_subscription_create_api($values, $ctx), fn () => rest_api_subscription_update_api(3, $values, $current, $ctx)] as $change) {
				rest_api_request_committed();

				expect(rest_api_test_refusal($change) !== '')->toBe($refused);
				expect(rest_api_request_state()['committed'])->toBe(!$refused);
			}
		}
	});

	it('keeps its key when it is switched off with its other values sent back unchanged', function () use ($ctx) {
		$current = ['url' => 'https://hooks.example.com/', 'events' => 'device.status_changed,operation.finished', 'enabled' => true, 'display_name' => 'ci'];

		// by a key that ends sooner and cannot read the events
		$GLOBALS['rest_api_test_db']['cell'] = 7;

		rest_api_subscription_update_api(3, ['enabled' => false, 'events' => 'operation.finished, device.status_changed'] + $current, $current, ['key_id' => 12, 'scopes' => 'subscriptions'] + $ctx);

		expect(rest_api_test_statements('UPDATE rest_api_subscriptions')[0][1])->toContain(9, 'device.status_changed,operation.finished')->not->toContain(12)->not->toContain('operation.finished, device.status_changed');
	});

	it('cannot be switched on when its signing key cannot be read', function () use ($ctx) {
		$GLOBALS['rest_api_test_db']['row'] = ['key_id' => 9, 'secret' => 'broken'];

		$current = ['url' => 'https://hooks.example.com/', 'events' => 'device.status_changed', 'enabled' => false];

		expect(rest_api_test_refusal(fn () => rest_api_subscription_update_api(3, ['enabled' => true], $current, $ctx)))->toBe('SIGNING_KEY_UNREADABLE');
		expect(rest_api_test_statements('UPDATE rest_api_subscriptions'))->toBe([]);

		// but it can be switched off
		expect(rest_api_test_refusal(fn () => rest_api_subscription_update_api(3, ['enabled' => false], ['enabled' => true] + $current, $ctx)))->toBe('');
	});

	it('drops waiting events when it is switched off or deleted', function () use ($ctx) {
		rest_api_subscription_update_api(3, ['enabled' => false], ['url' => 'https://hooks.example.com/', 'events' => 'device.status_changed', 'enabled' => true], $ctx);
		rest_api_subscription_delete_api(4, [], [], $ctx);

		expect(array_column(rest_api_test_statements('DELETE FROM rest_api_deliveries'), 1))->toBe([[3, 3], [4, 4]]);
		expect(rest_api_test_statements('DELETE FROM rest_api_subscriptions')[0][1])->toBe([4, 1]);
	});

	it('sends a test event at once, but not while it is off', function () use ($ctx) {
		expect(rest_api_test_refusal(fn () => rest_api_subscription_test_api(3, [], ['enabled' => false], $ctx)))->toBe('SUBSCRIPTION_DISABLED');

		$GLOBALS['rest_api_test_settings']['path_php_binary'] = '/usr/bin/php';
		$GLOBALS['rest_api_test_db']['cell']                  = fn (string $sql): int => str_contains($sql, 'SELECT revision') ? 7 : 0;

		rest_api_subscription_test_api(3, [], ['enabled' => true], $ctx);

		$row = rest_api_test_statements('INSERT INTO rest_api_deliveries')[0][1];

		expect(array_slice($row, 0, 2))->toBe([3, 7]);
		expect(json_decode($row[2], true))->toMatchArray(['type' => 'subscription.test', 'name' => 'subscriptions/3']);
		expect($GLOBALS['rest_api_test_calls'][0][2])->toContain('--deliver-events');
	});

	it('follows a renewed key', function () {
		$GLOBALS['rest_api_test_db']['row'] = ['id' => 9, 'user_id' => 1, 'name' => 'ci', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 0];
		$GLOBALS['rest_api_test_insert_id'] = 10;

		rest_api_key_replace(9, 1);

		expect(rest_api_test_statements('UPDATE rest_api_subscriptions')[0][1])->toBe([10, 9]);

		// before the old key stops, or a run in between would switch them off
		$order = array_column($GLOBALS['rest_api_test_sql'], 0);
		$at    = fn (string $needle): int => (int) array_key_first(array_filter($order, fn (string $sql): bool => str_contains($sql, $needle)));

		expect($at('UPDATE rest_api_subscriptions'))->toBeLessThan($at('SET rotated_to'));
	});
});

describe('event collection', function () {
	$down = [['id' => 5, 'state' => '1', 'previous' => '3']];
	$seen = [['id' => 5, 'description' => 'core router', 'hostname' => '192.0.2.5', 'site_id' => 2]];

	it('does nothing but forget old states while nobody subscribes or the API is off', function () {
		rest_api_test_event_db([]);

		expect(rest_api_events_collect())->toBe(0);
		expect(rest_api_test_statements('DELETE FROM rest_api_event_state'))->toHaveCount(1);

		// under the lock, or it could remove what a new subscription just recorded
		$order = array_column($GLOBALS['rest_api_test_sql'], 0);

		expect($order)->toHaveCount(5);
		expect($order[1])->toContain('INSERT IGNORE INTO rest_api_locks');
		expect($order[2])->toContain('FROM rest_api_subscriptions');
		expect($order[3])->toContain('DELETE FROM rest_api_event_state');

		$GLOBALS['rest_api_test_sql']                     = [];
		$GLOBALS['rest_api_test_settings']['api_enabled'] = '';

		expect(rest_api_events_collect())->toBe(0);
		expect($GLOBALS['rest_api_test_sql'])->toBe([]);
	});

	it('records the first look without sending anything', function () use ($down, $seen) {
		rest_api_test_event_db([rest_api_test_subscription()], [['previous' => null] + $down[0]], $seen, false);

		expect(rest_api_events_collect())->toBe(0);
		expect(rest_api_test_statements('INSERT INTO rest_api_deliveries'))->toBe([]);
		expect(rest_api_test_statements('INSERT INTO rest_api_event_state')[0][1])->toBe(['device']);
		expect(rest_api_test_statements('INSERT INTO rest_api_event_state')[1][1])->toBe(['device', 0, 'on']);
	});

	it('queues a change for each subscriber that may see the object', function () use ($down, $seen) {
		$narrow = rest_api_test_subscription(['id' => 4, 'scopes' => 'subscriptions']);
		$other  = rest_api_test_subscription(['id' => 6, 'events' => 'operation.finished']);

		rest_api_test_event_db([rest_api_test_subscription(), $narrow, $other], $down, $seen);

		expect(rest_api_events_collect(['device.status_changed']))->toBe(1);

		$queued = rest_api_test_statements('INSERT INTO rest_api_deliveries');

		expect($queued)->toHaveCount(1);
		expect(array_slice($queued[0][1], 0, 2))->toBe([3, 5]);

		$event = json_decode($queued[0][1][2], true);

		expect($event)->toMatchArray(['type' => 'device.status_changed', 'name' => 'devices/5']);
		expect($event['data'])->toMatchArray(['description' => 'core router', 'hostname' => '192.0.2.5', 'state' => 'down', 'previousState' => 'up']);
		expect($event['id'])->toMatch('/^evt_[0-9a-f]{32}$/');

		// queued before the state is recorded, so a crash in between repeats an event instead of losing it
		$order = array_values(array_filter(array_column($GLOBALS['rest_api_test_sql'], 0), fn (string $sql): bool => str_starts_with(ltrim($sql), 'INSERT INTO rest_api_')));

		expect($order[0])->toContain('rest_api_deliveries');
		expect($order[1])->toContain('rest_api_event_state');
	});

	it('goes on with the other events when one kind cannot be read', function () use ($down) {
		rest_api_test_event_db([rest_api_test_subscription(['events' => 'device.status_changed,operation.finished'])], $down);

		$rows                                 = $GLOBALS['rest_api_test_db']['assoc'];
		$GLOBALS['rest_api_test_db']['assoc'] = function (string $sql) use ($rows): array {
			if (str_contains($sql, 'FROM host AS h')) {
				throw new RuntimeException('no such column');
			}

			if (str_contains($sql, 'FROM rest_api_operations AS o') && !str_contains($sql, 'AS previous')) {
				return [['id' => 5, 'verb' => 'device.reindex', 'target' => 'devices/5', 'state' => 'succeeded', 'result' => '']];
			}

			return $rows($sql);
		};

		expect(rest_api_events_collect())->toBe(1);
		expect(json_decode(rest_api_test_statements('INSERT INTO rest_api_deliveries')[0][1][2], true)['type'])->toBe('operation.finished');
		expect(array_column(array_column(rest_api_test_statements('INSERT INTO rest_api_event_state'), 1), 0))->toBe(['operation']);
		expect(implode("\n", $GLOBALS['rest_api_test_log']))->toContain('could not collect device.status_changed events: no such column');
	});

	it('leaves out an object the owner may not see', function () use ($down) {
		rest_api_test_event_db([rest_api_test_subscription()], $down, []);

		expect(rest_api_events_collect(['device.status_changed']))->toBe(0);
		expect(rest_api_test_statements('INSERT INTO rest_api_deliveries'))->toBe([]);
		expect(rest_api_test_statements('INSERT INTO rest_api_event_state'))->toHaveCount(1);
	});

	it('keeps quiet about a device it has not seen before', function () use ($seen) {
		rest_api_test_event_db([rest_api_test_subscription()], [['id' => 5, 'state' => '3', 'previous' => null]], $seen);

		expect(rest_api_events_collect(['device.status_changed']))->toBe(0);
	});

	it('reports a finished operation once, without the object it returned', function () {
		$GLOBALS['rest_api_test_db']['cell']  = 'on';
		$GLOBALS['rest_api_test_db']['assoc'] = function (string $sql): array {
			if (str_contains($sql, 'HAVING')) {
				return [];
			}

			if (str_contains($sql, 'FROM rest_api_subscriptions')) {
				return [rest_api_test_subscription(['events' => 'operation.finished'])];
			}

			if (str_contains($sql, 'AS previous')) {
				return [['id' => 7, 'state' => 'succeeded', 'previous' => null]];
			}

			return [['id' => 7, 'verb' => 'device.reindex', 'target' => 'devices/5', 'state' => 'succeeded', 'result' => '{"@type":"x","hostname":"h"}']];
		};

		expect(rest_api_events_collect(['operation.finished']))->toBe(1);

		$event = json_decode(rest_api_test_statements('INSERT INTO rest_api_deliveries')[0][1][2], true);

		expect($event['name'])->toBe('operations/7');
		expect($event['data'])->toMatchArray(['verb' => 'device.reindex', 'target' => 'devices/5', 'state' => 'succeeded'])->not->toHaveKey('response')->not->toHaveKey('previousState');
	});

	it('switches off a subscription whose key is gone and skips one whose owner may not use it', function () use ($down, $seen) {
		rest_api_test_event_db([rest_api_test_subscription(['revoked' => 'on'])], $down, $seen);

		expect(rest_api_events_collect())->toBe(0);
		expect(rest_api_test_statements("SET enabled = ''")[0][1])->toBe(['The API key it was made with is revoked', 3, 5]);

		$GLOBALS['rest_api_test_sql'] = [];

		foreach ([[['user_enabled' => ''], []], [['blocked' => 'on'], []], [[], [31]], [[], [30]]] as $i => [$with, $denied]) {
			$GLOBALS['rest_api_test_denied_realms'] = $denied;

			// realms are looked up once per user
			rest_api_test_event_db([rest_api_test_subscription(['user_id' => 90 + $i] + $with)], $down, $seen);

			expect(rest_api_subscriptions_live())->toBe([]);
			expect(rest_api_events_collect())->toBe(0);
		}

		expect(rest_api_test_statements("SET enabled = ''"))->toBe([]);
	});

	it('keeps the events of a locked owner and sends them once the lock has ended', function (int $attempts, int $ago, bool $served) use ($down, $seen) {
		$GLOBALS['rest_api_test_settings'] = ['secpass_lockfailed' => '3', 'secpass_unlocktime' => '10'] + $GLOBALS['rest_api_test_settings'];

		rest_api_test_event_db([rest_api_test_subscription(['locked' => 'on', 'failed_attempts' => (string) $attempts, 'lastfail' => (string) (time() - $ago)])], $down, $seen);

		expect(rest_api_events_collect())->toBe(1);
		expect(rest_api_subscriptions_live())->toHaveCount($served ? 1 : 0);
		expect(rest_api_test_statements("SET enabled = ''"))->toBe([]);
	})->with([
		'failed sign-ins, unlock time passed'      => [3, 660, true],
		'failed sign-ins, unlock time not reached' => [3, 540, false],
		'administrator'                            => [0, 660, false],
	]);

	it('drops the oldest events of a subscription that has too many', function () use ($down, $seen) {
		rest_api_test_event_db([rest_api_test_subscription()], $down, $seen);

		$rows                                 = $GLOBALS['rest_api_test_db']['assoc'];
		$GLOBALS['rest_api_test_db']['assoc'] = fn (string $sql): array => str_contains($sql, 'HAVING') ? [['subscription_id' => 3, 'waiting' => REST_API_DELIVERY_LIMIT + 4]] : $rows($sql);

		rest_api_events_collect(['device.status_changed']);

		[$sql, $params] = rest_api_test_statements('DELETE FROM rest_api_deliveries')[0];

		expect($sql)->toContain('ORDER BY id')->toContain('LIMIT 4');
		expect($params)->toBe([3]);
	});
});

describe('delivery', function () {
	/**
	 * Run one delivery and return what was sent.
	 *
	 * @param array<string,mixed>            $subscription Row.
	 * @param array{status:int,error:string} $answer       Answer of the receiver.
	 *
	 * @return array<int,array{0:string,1:array<int,string>,2:string}>
	 */
	$deliver = function (array $subscription, array $answer): array {
		$GLOBALS['rest_api_test_turn']        = 0;
		$GLOBALS['rest_api_test_db']['assoc'] = function (string $sql) use ($subscription): array {
			if (str_contains($sql, 'FROM rest_api_subscriptions')) {
				return $GLOBALS['rest_api_test_turn']++ < 2 ? [$subscription] : [];
			}

			return [['id' => 21, 'payload' => '{"id":"evt_1"}'], ['id' => 22, 'payload' => '{"id":"evt_2"}']];
		};

		$sent = [];

		rest_api_webhooks_deliver(5, function (string $url, array $headers, string $body) use (&$sent, $answer): array {
			$sent[] = [$url, $headers, $body];

			return $answer;
		});

		return $sent;
	};

	it('sends waiting events together, signed over the exact body', function () use ($deliver) {
		$sent = $deliver(rest_api_test_subscription(['failures' => 2, 'failing_since' => date('Y-m-d H:i:s')]), ['status' => 204, 'error' => '']);

		expect($sent)->toHaveCount(1);

		[$url, $headers, $body] = $sent[0];

		expect($url)->toBe('https://hooks.example.com/cacti');
		expect($headers)->toContain('X-Cacti-Signature-256: sha256=' . hash_hmac('sha256', $body, 'whsec_test'))->toContain('Content-Type: application/json');

		$document = json_decode($body, true);

		expect($document)->toMatchArray(['subscription' => 'subscriptions/3', 'events' => [['id' => 'evt_1'], ['id' => 'evt_2']]]);
		expect(abs(strtotime($document['sendTime']) - time()))->toBeLessThan(10);
		expect(rest_api_test_statements('DELETE FROM rest_api_deliveries')[0][1])->toBe([21, 22]);
		expect(rest_api_test_statements('failures = 0')[0][1])->toBe([204, 3, 5]);
	});

	it('keeps the events and waits longer after each failure', function () use ($deliver) {
		$deliver(rest_api_test_subscription(['failures' => 2, 'failing_since' => date('Y-m-d H:i:s', time() - 120)]), ['status' => 500, 'error' => '']);

		expect(rest_api_test_statements('DELETE FROM rest_api_deliveries'))->toBe([]);
		expect(rest_api_test_statements('failures = failures + 1')[0][1])->toBe([240, 500, 'HTTP 500', 3, 5]);
		expect(array_map('rest_api_webhook_retry_delay', [0, 1, 5, 6, 60]))->toBe([60, 120, 1920, 3600, 3600]);
	});

	it('gives up after a day of failures, or at once when the receiver is gone', function (array $with, int $status, string $reason) use ($deliver) {
		$GLOBALS['rest_api_test_db']['cell'] = fn (string $sql): int => str_contains($sql, 'failing_since < NOW() - INTERVAL 1 DAY') ? 1 : 0;

		$deliver(rest_api_test_subscription($with), ['status' => $status, 'error' => '']);

		expect(rest_api_test_statements("SET enabled = ''")[0][1])->toBe([$reason, 3, 5]);
		expect(rest_api_test_statements('DELETE FROM rest_api_deliveries')[0][1])->toBe([3, 3]);
	})->with([
		'a day'   => [['failures' => 30, 'failing_since' => date('Y-m-d H:i:s', time() - 90000)], 503, 'Deliveries failed for 24 hours: HTTP 503'],
		'410'     => [[], 410, 'The receiver answered 410 Gone'],
		'no key'  => [['secret' => 'broken'], 200, 'Its signing key cannot be read; delete it and create it again'],
	]);

	it('leaves a subscription alone that was changed while its old address was tried', function () use ($deliver) {
		$GLOBALS['rest_api_test_affected'] = 0;

		$deliver(rest_api_test_subscription(), ['status' => 410, 'error' => '']);

		expect(rest_api_test_statements('DELETE FROM rest_api_deliveries'))->toBe([]);
		expect(implode("\n", $GLOBALS['rest_api_test_log']))->not->toContain('switched off');
	});

	it('does not send to an address that is no longer allowed', function () use ($deliver) {
		expect($deliver(rest_api_test_subscription(['url' => 'http://hooks.example.com/']), ['status' => 200, 'error' => '']))->toBe([]);
		expect(rest_api_test_statements('failures = failures + 1')[0][1][1])->toBe(0);
	});

	it('stops when sent events cannot be removed, instead of sending them again', function () use ($deliver) {
		$GLOBALS['rest_api_test_db']['execute'] = fn (string $sql): bool => !str_contains($sql, 'DELETE FROM rest_api_deliveries');

		expect(fn () => $deliver(rest_api_test_subscription(), ['status' => 200, 'error' => '']))->toThrow(RuntimeException::class);
	});

	it('stops when a failure cannot be recorded, instead of trying again at once', function () use ($deliver) {
		$GLOBALS['rest_api_test_db']['execute'] = fn (string $sql): bool => !str_contains($sql, 'failures = failures + 1');

		expect(fn () => $deliver(rest_api_test_subscription(), ['status' => 500, 'error' => '']))->toThrow(RuntimeException::class);
	});

	it('does not send to a private address after the setting was switched off', function () use ($deliver) {
		$subscription = rest_api_test_subscription(['url' => 'https://10.0.0.5/']);

		expect($deliver($subscription, ['status' => 200, 'error' => '']))->toBe([]);

		$GLOBALS['rest_api_test_settings']['rest_api_webhook_private_network'] = 'on';

		expect($deliver($subscription, ['status' => 200, 'error' => '']))->toHaveCount(1);
	});

	it('frees its place when it is done', function () {
		$GLOBALS['rest_api_test_registry'] = true;

		rest_api_webhooks_worker(5);

		expect($GLOBALS['rest_api_test_calls'])->toContain(['unregister_process', 'rest_api', 'webhooks', 0]);
	});

	it('runs one worker at a time, and only when something is due', function () {
		$GLOBALS['rest_api_test_registry'] = false;

		expect(rest_api_webhooks_worker(5))->toBe(0);
		expect($GLOBALS['rest_api_test_calls'][0])->toBe(['register_process_start', 'rest_api', 'webhooks', 0, 600]);
		expect($GLOBALS['rest_api_test_sql'])->toBe([]);

		$GLOBALS['rest_api_test_settings']['path_php_binary'] = '/usr/bin/php';
		$GLOBALS['rest_api_test_calls']                       = [];
		$GLOBALS['rest_api_test_db']['cell']                  = 0;

		rest_api_webhooks_poller_bottom();

		expect($GLOBALS['rest_api_test_calls'])->toBe([]);
	});

	it('never passes a failure on to the poller', function () {
		$GLOBALS['rest_api_test_db']['assoc'] = function (): array {
			throw new RuntimeException('database gone');
		};

		rest_api_webhooks_poller_bottom();

		expect(implode("\n", $GLOBALS['rest_api_test_log']))->toContain('webhooks failed: database gone');
	});
});

describe('stored signing keys', function () {
	it('cannot be read after a change', function () {
		$sealed = rest_api_webhook_seal('whsec_abc');

		expect($sealed)->not->toContain('whsec_abc');
		expect(rest_api_webhook_open($sealed))->toBe('whsec_abc');
		expect(rest_api_webhook_open(substr($sealed, 0, -4) . 'AAAA'))->toBe('');
		expect(rest_api_webhook_open(''))->toBe('');
	});
});
