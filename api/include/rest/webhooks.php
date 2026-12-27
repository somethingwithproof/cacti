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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use Cacti\Http\AddressGuard;

/*
 * Webhooks: subscriptions of administrators to changes in Cacti.
 *
 * The poller compares the state of devices, thresholds and operations with
 * the state it saw last and queues an event for every subscriber that may see
 * the object.  A background worker sends the queue, so a slow receiver never
 * holds up polling.
 */

// more than this many events waiting for one receiver: the oldest are dropped
define('REST_API_DELIVERY_LIMIT', 10000);

// subscriptions one account may have
define('REST_API_SUBSCRIPTION_LIMIT', 20);

// events in one request to a receiver, and objects in one lookup
define('REST_API_EVENT_BATCH', 100);

/**
 * The events a subscription can name.
 *
 * Each compares a state column with the state seen last: from, where and
 * state are SQL over the alias "o".  known says a state seen for the first
 * time is news in itself, as a finished operation is; a new device is not.
 *
 * @return array<string,array{kind:string,resource:string,plugin:string,from:string,where:string,state:string,known:bool,mask:string,states:array<int|string,string>,description:string}>
 */
function rest_api_event_types() : array {
	return [
		'device.status_changed' => [
			'kind'        => 'device',
			'resource'    => 'devices',
			'plugin'      => '',
			'from'        => 'host',
			'where'       => "o.deleted = '' AND o.disabled = ''",
			'state'       => 'o.status',
			'known'       => false,
			'mask'        => 'id,description,hostname,site_id',
			'states'      => [0 => 'unknown', 1 => 'down', 2 => 'recovering', 3 => 'up'],
			'description' => 'A device went down, is recovering or came up.',
		],
		'threshold.state_changed' => [
			'kind'        => 'threshold',
			'resource'    => 'thresholds',
			'plugin'      => 'thold',
			'from'        => 'thold_data',
			'where'       => "o.thold_enabled = 'on'",
			'state'       => 'o.thold_alert',
			'known'       => false,
			'mask'        => 'id,display_name,host_id,device,local_graph_id,lastread',
			'states'      => [0 => 'normal', 1 => 'low', 2 => 'high'],
			'description' => 'A threshold was breached or returned to normal (thold plugin).',
		],
		'operation.finished' => [
			'kind'        => 'operation',
			'resource'    => 'operations',
			'plugin'      => '',
			'from'        => 'rest_api_operations',
			'where'       => "o.state IN ('succeeded', 'failed', 'cancelled')",
			'state'       => 'o.state',
			'known'       => true,
			'mask'        => '',
			'states'      => [],
			'description' => 'A long-running operation succeeded, failed or was cancelled.',
		],
	];
}

/**
 * Normalise a list of event names.
 *
 * @param string $events Comma separated names.
 *
 * @return string|false Sorted, comma separated; false for an empty list or an unknown name.
 */
function rest_api_events_normalize(string $events) : string|false {
	$names = array_unique(array_filter(array_map('trim', explode(',', $events)), fn (string $name) : bool => $name !== ''));

	if ($names === [] || array_diff($names, array_keys(rest_api_event_types())) !== []) {
		return false;
	}

	sort($names);

	return implode(',', $names);
}

/**
 * Why an address cannot receive events.
 *
 * A name is only resolved, and its addresses checked, when something is sent.
 *
 * @param string $url Address.
 *
 * @return string '' when it can.
 */
function rest_api_webhook_url_error(string $url) : string {
	$parts = preg_match('/^[\x21-\x7e]{1,1024}$/D', $url) ? parse_url($url) : false;

	if ($parts === false || empty($parts['host']) || empty($parts['scheme'])) {
		return 'must be a complete URL such as https://hooks.example.com/cacti';
	}

	$allowed = rest_api_setting('rest_api_webhook_allow_http') === 'on' ? ['https', 'http'] : ['https'];

	if (!in_array(strtolower($parts['scheme']), $allowed, true)) {
		return 'must start with https://';
	}

	if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
		return 'may not contain a user name, a password or a #fragment';
	}

	return rest_api_webhook_host_allowed($parts['host']) ? '' : 'must have a host name or a public address; the administrator can allow private networks';
}

/**
 * Check what a subscription is about to be saved with.
 *
 * @param string              $url    Address.
 * @param string              $events Comma separated event names.
 * @param array<string,mixed> $ctx    Caller.
 *
 * @return string The normalised event names.
 *
 * @throws Rest_Api_Error
 */
function rest_api_subscription_check(string $url, string $events, array $ctx) : string {
	$error = rest_api_webhook_url_error($url);

	if ($error !== '') {
		throw new Rest_Api_Error(400, 'INVALID_VALUE', 'url ' . $error, ['field' => 'url'], [], 'url');
	}

	$types = rest_api_event_types();
	$names = rest_api_events_normalize($events);

	if ($names === false) {
		throw new Rest_Api_Error(400, 'INVALID_VALUE', 'events must be a comma separated list of: ' . implode(', ', array_keys($types)), ['field' => 'events'], [], 'events');
	}

	foreach (explode(',', $names) as $name) {
		$res = rest_api_resource($types[$name]['resource'], $types[$name]['plugin']);

		if ($res === null) {
			throw new Rest_Api_Error(400, 'EVENT_UNAVAILABLE', $name . ' needs the ' . $types[$name]['plugin'] . ' plugin and its resources in this API', ['field' => 'events'], [], 'events');
		}

		if (!rest_api_scope_allows(rest_api_str($ctx['scopes'] ?? '*'), $res['scope'])) {
			throw new Rest_Api_Error(403, 'SCOPE_ESCALATION', 'This key may not read ' . $res['path'] . ', so it cannot subscribe to ' . $name, ['scope' => $res['scope']], [], 'events');
		}
	}

	return $names;
}

/**
 * Whether a key stops working before the one a subscription belongs to.
 *
 * @param int $key_id Key of the request.
 * @param int $owner  Key the subscription belongs to.
 *
 * @return bool
 */
function rest_api_subscription_key_shorter(int $key_id, int $owner) : bool {
	return !empty(db_fetch_cell_prepared("SELECT 1
		FROM rest_api_keys AS k
		INNER JOIN rest_api_keys AS o
		ON o.id = ?
		WHERE k.id = ?
		AND o.revoked = ''
		AND COALESCE(k.grace_until, k.expires, '9999-12-31') < COALESCE(o.grace_until, o.expires, '9999-12-31')",
		[$owner, $key_id]));
}

/**
 * Create a subscription.
 *
 * @param array<string,mixed> $values Values.
 * @param array<string,mixed> $ctx    Caller.
 *
 * @return array{id:int,extra:array<string,string>}
 *
 * @throws Rest_Api_Error
 */
function rest_api_subscription_create_api(array $values, array $ctx) : array {
	$user_id = rest_api_int($ctx['user_id']);
	$url     = rest_api_str($values['url'] ?? '');
	$events  = rest_api_subscription_check($url, rest_api_str($values['events'] ?? ''), $ctx);

	$key_id  = rest_api_int($ctx['key_id']);
	$key     = 'whsec_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

	$sealed  = rest_api_webhook_seal($key);

	// until the row is made nothing has changed, so a refusal can be retried with the same retry key
	rest_api_request_committed(false);

	// a renewal moves the subscriptions of a key under the same lock
	$id = rest_api_write_locked('keyLimits/' . $user_id, function () use ($user_id, $key_id, $values, $url, $events, $sealed) : int {
		if (!empty(db_fetch_cell_prepared('SELECT rotated_to
			FROM rest_api_keys
			WHERE id = ?',
			[$key_id]))) {
			throw new Rest_Api_Error(403, 'KEY_RENEWED', 'This key was renewed and stops soon, and the subscription would stop with it; use its replacement');
		}

		if (rest_api_int(db_fetch_cell_prepared('SELECT COUNT(*)
			FROM rest_api_subscriptions
			WHERE user_id = ?',
			[$user_id])) >= REST_API_SUBSCRIPTION_LIMIT) {
			throw new Rest_Api_Error(400, 'SUBSCRIPTION_LIMIT_REACHED', 'An account can have at most ' . REST_API_SUBSCRIPTION_LIMIT . ' subscriptions', ['limit' => REST_API_SUBSCRIPTION_LIMIT]);
		}

		rest_api_request_committed();

		db_execute_prepared('INSERT INTO rest_api_subscriptions
			(user_id, key_id, name, url, events, secret, enabled, created)
			VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
			[$user_id, $key_id, rest_api_str($values['display_name'] ?? ''), $url, $events, $sealed, ($values['enabled'] ?? true) ? 'on' : '']);

		return rest_api_int(db_fetch_insert_id());
	});

	rest_api_events_begin($events);

	return ['id' => $id, 'extra' => ['signing_key' => $key]];
}

/**
 * Change a subscription.
 *
 * It belongs to the key that last changed its address or events or switched
 * it on.  That key must be able to read the events itself, or a key
 * limited to subscriptions could have another key's events sent to an address
 * of its own.  It must also last as long as the key before it: what an
 * expiring key sets up must not go on under a key that does not expire.
 * Another name changes nothing else, so any key may give it one.
 *
 * @param int                 $id      Subscription id.
 * @param array<string,mixed> $values  Changed values.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_subscription_update_api(int $id, array $values, array $current, array $ctx) : void {
	$new = $values + $current;
	$url = rest_api_str($new['url'] ?? '');

	// what is sent back unchanged is no change
	$enabled = !empty($new['enabled']);
	$moved   = $url !== rest_api_str($current['url'] ?? '') || rest_api_events_normalize(rest_api_str($new['events'] ?? '')) !== rest_api_str($current['events'] ?? '');

	// one that is only renamed or switched off need not be valid any more
	$events  = $moved || ($enabled && empty($current['enabled']))
		? rest_api_subscription_check($url, rest_api_str($new['events'] ?? ''), $ctx)
		: rest_api_str($current['events'] ?? '');

	$user_id = rest_api_int($ctx['user_id']);
	$name    = rest_api_str($new['display_name'] ?? '');
	$changed = $moved || $enabled !== !empty($current['enabled']);
	$stop    = !$enabled && !$moved;
	$enabled = $enabled ? 'on' : '';

	// Cacti may have switched it off since it was read, and must not be overruled by a new name
	if (!$changed) {
		db_execute_prepared('UPDATE rest_api_subscriptions
			SET name = ?
			WHERE id = ?
			AND user_id = ?',
			[$name, $id, $user_id]);

		return;
	}

	rest_api_request_committed(false);

	// a renewal moves the subscriptions of a key under the same lock
	rest_api_write_locked('keyLimits/' . $user_id, function () use ($id, $user_id, $ctx, $stop, $name, $url, $events, $enabled) : void {
		$row = rest_api_row(db_fetch_row_prepared('SELECT key_id, secret
			FROM rest_api_subscriptions
			WHERE id = ?',
			[$id]));

		$key_id = $owner = rest_api_int($row['key_id'] ?? 0);

		// any key may switch it off
		if (!$stop) {
			$key_id = rest_api_int($ctx['key_id']);

			if (rest_api_subscription_key_shorter($key_id, $owner)) {
				throw new Rest_Api_Error(403, 'KEY_EXPIRES_SOONER', 'This key stops working before the key the subscription belongs to; use that one, or one that lasts as long');
			}
		}

		if ($enabled === 'on' && rest_api_webhook_open(rest_api_str($row['secret'] ?? '')) === '') {
			throw new Rest_Api_Error(400, 'SIGNING_KEY_UNREADABLE', 'Cacti cannot read the signing key of this subscription any more; delete it and create it again');
		}

		rest_api_request_committed();

		// first the revision, while the row still has its old values: what waits was made for those
		db_execute_prepared('UPDATE rest_api_subscriptions
			SET revision = revision + IF(BINARY url != ? OR events != ? OR key_id != ? OR enabled != ?, 1, 0),
				name = ?, url = ?, events = ?, enabled = ?, key_id = ?,
				failures = 0, failing_since = NULL, next_attempt = NULL, disabled_reason = \'\'
			WHERE id = ?
			AND user_id = ?',
			[$url, $events, $key_id, $enabled, $name, $url, $events, $enabled, $key_id, $id, $user_id]);
	});

	rest_api_deliveries_drop($id);

	if ($enabled === 'on') {
		rest_api_events_begin($events);
	}
}

/**
 * Delete a subscription and what still waits for it.
 *
 * @param int                 $id      Subscription id.
 * @param array<string,mixed> $params  Query parameters.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_subscription_delete_api(int $id, array $params, array $current, array $ctx) : void {
	db_execute_prepared('DELETE FROM rest_api_subscriptions
		WHERE id = ?
		AND user_id = ?',
		[$id, rest_api_int($ctx['user_id'])]);

	rest_api_deliveries_drop($id);
}

/**
 * Send a test event to a subscription.
 *
 * @param int                 $id      Subscription id.
 * @param array<string,mixed> $body    Request body.
 * @param array<string,mixed> $current Current resource.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 *
 * @throws Rest_Api_Error
 */
function rest_api_subscription_test_api(int $id, array $body, array $current, array $ctx) : void {
	if (empty($current['enabled'])) {
		throw new Rest_Api_Error(400, 'SUBSCRIPTION_DISABLED', 'The subscription is switched off; set enabled to true first');
	}

	$revision = rest_api_int(db_fetch_cell_prepared('SELECT revision
		FROM rest_api_subscriptions
		WHERE id = ?',
		[$id]));

	rest_api_deliveries_add([[$id, $revision, rest_api_event_document('subscription.test', 'subscriptions/' . $id, [])]]);

	// now, even while it waits to retry a failure
	db_execute_prepared('UPDATE rest_api_subscriptions
		SET next_attempt = NULL
		WHERE id = ?',
		[$id]);

	rest_api_webhooks_kick();
}

/**
 * Enabled subscriptions whose owner and key may still use the API.
 *
 * One whose key was revoked, expired or deleted is switched off.  One whose
 * owner is disabled, blocked or no administrator any more is left alone, and
 * works again when they are.  While the owner is locked nothing is sent, but
 * events are still collected: failed sign-ins of anyone can lock an account,
 * and must not make its events disappear.
 *
 * @param string $and    Extra SQL condition.
 * @param bool   $locked Include those of locked owners.
 *
 * @return array<int,RestApiRow>
 */
function rest_api_subscriptions_live(string $and = '', bool $locked = false) : array {
	$rows = rest_api_rows(db_fetch_assoc('SELECT s.*, k.id AS found_key, k.scopes, k.revoked, k.expires, k.grace_until,
		u.enabled AS user_enabled, u.locked, u.failed_attempts, u.lastfail, l.blocked
		FROM rest_api_subscriptions AS s
		LEFT JOIN rest_api_keys AS k
		ON k.id = s.key_id
		LEFT JOIN user_auth AS u
		ON u.id = s.user_id
		LEFT JOIN rest_api_user_limits AS l
		ON l.user_id = s.user_id
		WHERE s.enabled = \'on\' ' . $and . '
		ORDER BY s.id'));

	return array_values(array_filter($rows, function (array $row) use ($locked) : bool {
		$status = empty($row['found_key']) ? 'deleted' : rest_api_key_status($row);

		if (in_array($status, ['deleted', 'revoked', 'expired'], true)) {
			rest_api_subscription_disable($row, 'The API key it was made with is ' . $status);

			return false;
		}

		$user_id = rest_api_int($row['user_id']);

		return ($row['user_enabled'] ?? '') === 'on' && ($row['blocked'] ?? '') !== 'on'
			&& ($locked || ($row['locked'] ?? '') !== 'on' || rest_api_lock_expired($row))
			&& rest_api_user_can_use_api($user_id) && rest_api_user_is_admin($user_id);
	}));
}

/**
 * Switch a subscription off and drop what waits for it, unless it was
 * changed since it was read: a failure of its old address says nothing
 * about the new one.
 *
 * @param RestApiRow $row    Subscription.
 * @param string     $reason Shown to its owner.
 *
 * @return void
 */
function rest_api_subscription_disable(array $row, string $reason) : void {
	$id = rest_api_int($row['id']);

	db_execute_prepared("UPDATE rest_api_subscriptions
		SET enabled = '', disabled_reason = ?, revision = revision + 1
		WHERE id = ?
		AND revision = ?",
		[mb_substr($reason, 0, 255), $id, rest_api_int($row['revision'])]);

	if (db_affected_rows() < 1) {
		return;
	}

	rest_api_deliveries_drop($id);

	cacti_log('WARNING: RESTAPI switched off webhook subscription ' . $id . ': ' . $reason, false, 'RESTAPI');
}

/**
 * Drop the events waiting for a subscription that is gone, or that were made
 * for an earlier address, choice of events or key.
 *
 * @param int $id Subscription id.
 *
 * @return void
 */
function rest_api_deliveries_drop(int $id) : void {
	db_execute_prepared('DELETE FROM rest_api_delivery_history
		WHERE subscription_id = ?
		AND revision NOT IN (SELECT revision FROM rest_api_subscriptions WHERE id = ?)',
		[$id, $id]);

	db_execute_prepared('DELETE FROM rest_api_deliveries
		WHERE subscription_id = ?
		AND revision NOT IN (SELECT revision FROM rest_api_subscriptions WHERE id = ?)',
		[$id, $id]);
}

/**
 * Queue events.
 *
 * @param array<int,array{0:int,1:int,2:string}> $rows Subscription id, its revision and the event.
 *
 * @return void
 *
 * @throws RuntimeException
 */
function rest_api_deliveries_add(array $rows) : void {
	foreach (array_chunk($rows, REST_API_EVENT_BATCH) as $chunk) {
		if (db_execute_prepared('INSERT INTO rest_api_deliveries
			(subscription_id, revision, payload, created)
			VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, NOW())')),
			array_merge(...$chunk)) === false) {
			throw new RuntimeException('events could not be queued');
		}
	}

	rest_api_deliveries_trim();
}

/**
 * One event as it is sent.
 *
 * @param string              $type Event name.
 * @param string              $name Resource name of the object.
 * @param array<string,mixed> $data What is known about it.
 *
 * @return string JSON.
 */
function rest_api_event_document(string $type, string $name, array $data) : string {
	return rest_api_response_body([
		'id'          => 'evt_' . bin2hex(random_bytes(16)),
		'type'        => $type,
		'create_time' => gmdate('Y-m-d\TH:i:s\Z'),
		'name'        => $name,
		'data'        => $data === [] ? new stdClass() : $data,
	]);
}

/**
 * Compare states with the last ones seen and queue an event for each change.
 *
 * @param array<string>|null $only Event names to look at, null for all.
 *
 * @return int Events queued.
 */
function rest_api_events_collect(?array $only = null) : int {
	if (!rest_api_webhooks_active()) {
		return 0;
	}

	try {
		$lock = rest_api_write_lock('events', 5.0, 300);
	} catch (Rest_Api_Error) {
		// another process is doing the same
		return 0;
	}

	$queued = 0;

	try {
		// read under the lock: a subscription made since would lose the states recorded for it
		$live = rest_api_subscriptions_live('', true);

		// states kept from an earlier subscription would turn into old news later
		if ($live === []) {
			db_execute('DELETE FROM rest_api_event_state');

			return 0;
		}

		foreach (rest_api_event_types() as $type => $def) {
			if ($only !== null && !in_array($type, $only, true)) {
				continue;
			}

			try {
				$queued += rest_api_events_collect_type($type, $def, $live);
			} catch (Throwable $e) {
				// its states are not recorded, so the next run tries again; the other events must not wait for that
				cacti_log('WARNING: RESTAPI could not collect ' . $type . ' events: ' . $e->getMessage(), false, 'RESTAPI');
			}
		}
	} finally {
		rest_api_write_unlock('events', $lock);
	}

	return $queued;
}

/**
 * Start to follow events: record the present states, so that everything
 * after a subscription was made is news.  Where another subscription follows
 * them already, news since the last poll counts as well.
 *
 * @param string $events Comma separated event names.
 *
 * @return void
 */
function rest_api_events_begin(string $events) : void {
	try {
		rest_api_write_locked('events', function () use ($events) : void {
			foreach (array_intersect_key(rest_api_event_types(), array_flip(explode(',', $events))) as $def) {
				if (!rest_api_events_followed($def['kind'])) {
					rest_api_events_baseline($def);
				}
			}
		});
	} catch (Rest_Api_Error) {
		// a long collection holds the lock; the next one starts from what it finds
	}
}

/**
 * Whether the states of a kind of object were recorded before.
 *
 * @param string $kind Kind.
 *
 * @return bool
 */
function rest_api_events_followed(string $kind) : bool {
	return !empty(db_fetch_cell_prepared('SELECT state
		FROM rest_api_event_state
		WHERE kind = ?
		AND object_id = 0',
		[$kind]));
}

/**
 * Record the present states of a kind of object, and that this was done.
 *
 * @param array{kind:string,resource:string,plugin:string,from:string,where:string,state:string,known:bool,mask:string,states:array<int|string,string>,description:string} $def Event definition.
 *
 * @return void
 */
function rest_api_events_baseline(array $def) : void {
	if (db_execute_prepared('INSERT INTO rest_api_event_state
		(kind, object_id, state)
		SELECT ?, o.id, ' . $def['state'] . '
		FROM ' . $def['from'] . ' AS o
		WHERE ' . $def['where'] . '
		ON DUPLICATE KEY UPDATE state = VALUES(state)',
		[$def['kind']]) !== false) {
		rest_api_event_states_save([$def['kind'], 0, 'on']);
	}
}

/**
 * Queue the changes of one kind of object.
 *
 * @param string                                                                                                                                                           $type Event name.
 * @param array{kind:string,resource:string,plugin:string,from:string,where:string,state:string,known:bool,mask:string,states:array<int|string,string>,description:string} $def  Event definition.
 * @param array<int,RestApiRow>                                                                                                                                            $live Subscriptions that may be sent something.
 *
 * @return int Events queued.
 */
function rest_api_events_collect_type(string $type, array $def, array $live) : int {
	$res         = rest_api_resource($def['resource'], $def['plugin']);
	$subscribers = array_filter($live, fn (array $row) : bool => in_array($type, explode(',', rest_api_str($row['events'])), true));

	if ($res === null || $subscribers === []) {
		db_execute_prepared('DELETE FROM rest_api_event_state
			WHERE kind = ?',
			[$def['kind']]);

		return 0;
	}

	if (!rest_api_events_followed($def['kind'])) {
		rest_api_events_baseline($def);

		return 0;
	}

	$queued = 0;
	$after  = 0;
	$limit  = 500;

	do {
		$rows = rest_api_rows(db_fetch_assoc_prepared('SELECT o.id, ' . $def['state'] . ' AS state, e.state AS previous
			FROM ' . $def['from'] . ' AS o
			LEFT JOIN rest_api_event_state AS e
			ON e.kind = ?
			AND e.object_id = o.id
			WHERE ' . $def['where'] . '
			AND o.id > ?
			AND (e.state IS NULL OR e.state != ' . $def['state'] . ')
			ORDER BY o.id
			LIMIT ' . $limit,
			[$def['kind'], $after]));

		if ($rows === []) {
			break;
		}

		$after   = rest_api_int(end($rows)['id']);
		$changes = array_filter($rows, fn (array $row) : bool => $def['known'] || $row['previous'] !== null);

		if ($changes !== []) {
			$events = rest_api_events_for($type, $def, $res, array_values($changes), $subscribers);

			rest_api_deliveries_add($events);

			$queued += count($events);
		}

		$states = [];

		foreach ($rows as $row) {
			array_push($states, $def['kind'], rest_api_int($row['id']), rest_api_str($row['state']));
		}

		rest_api_event_states_save($states);
	} while (count($rows) === $limit);

	return $queued;
}

/**
 * Remember states.
 *
 * @param array<int,int|string> $values Kind, object id and state of each, one after the other.
 *
 * @return void
 */
function rest_api_event_states_save(array $values) : void {
	db_execute_prepared('INSERT INTO rest_api_event_state
		(kind, object_id, state)
		VALUES ' . implode(', ', array_fill(0, intdiv(count($values), 3), '(?, ?, ?)')) . '
		ON DUPLICATE KEY UPDATE state = VALUES(state)',
		$values);
}

/**
 * The events each subscriber gets for a list of changes: those of objects
 * its owner may see and its key may read.
 *
 * @param string                                                                                                                                                           $type        Event name.
 * @param array{kind:string,resource:string,plugin:string,from:string,where:string,state:string,known:bool,mask:string,states:array<int|string,string>,description:string} $def         Event definition.
 * @param RestApiResource                                                                                                                                                  $res         Resource of the objects.
 * @param array<int,RestApiRow>                                                                                                                                            $changes     Id, state and previous state.
 * @param array<int,RestApiRow>                                                                                                                                            $subscribers Subscriptions.
 *
 * @return array<int,array{0:int,1:int,2:string}> Subscription id and event.
 */
function rest_api_events_for(string $type, array $def, array $res, array $changes, array $subscribers) : array {
	$readers = [];

	foreach ($subscribers as $row) {
		if (rest_api_resource_allowed($res, rest_api_int($row['user_id']), rest_api_str($row['scopes']))) {
			$readers[rest_api_int($row['user_id'])][rest_api_int($row['id'])] = rest_api_int($row['revision']);
		}
	}

	$changes = array_column($changes, null, 'id');
	$text    = fn (mixed $state) : string => $def['states'][rest_api_str($state)] ?? rest_api_str($state);
	$size    = max(1, min(REST_API_EVENT_BATCH, rest_api_page_size_limits()['max']));
	$events  = [];

	foreach ($readers as $user_id => $subscriptions) {
		foreach (array_chunk(array_keys($changes), $size) as $ids) {
			$params  = ['page_size' => (string) $size] + ($def['mask'] === '' ? [] : ['read_mask' => $def['mask']]);
			$objects = rest_api_run_query($res, $user_id, $params, [['id', 'in', $ids]])['data'];

			foreach (is_array($objects) ? $objects : [] as $object) {
				$name   = is_array($object) ? rest_api_str($object['name'] ?? '') : '';
				$change = $changes[(int) substr($name, (int) strrpos($name, '/') + 1)] ?? null;

				if (!is_array($object) || $change === null) {
					continue;
				}

				$data = is_array($object['metadata'] ?? null) ? $object['metadata'] : $object;

				unset($data['name'], $data['@type']);

				$data['state'] = $text($change['state']);

				if ($change['previous'] !== null) {
					$data['previous_state'] = $text($change['previous']);
				}

				$event = rest_api_event_document($type, $name, $data);

				foreach ($subscriptions as $id => $revision) {
					$events[] = [$id, $revision, $event];
				}
			}
		}
	}

	return $events;
}

/**
 * Drop the oldest events of subscriptions that have too many waiting.
 *
 * @return void
 */
function rest_api_deliveries_trim() : void {
	$rows = rest_api_rows(db_fetch_assoc_prepared('SELECT subscription_id, COUNT(*) AS waiting
		FROM rest_api_deliveries
		GROUP BY subscription_id
		HAVING COUNT(*) > ?',
		[REST_API_DELIVERY_LIMIT]));

	foreach ($rows as $row) {
		$over = rest_api_int($row['waiting']) - REST_API_DELIVERY_LIMIT;

		db_execute_prepared('DELETE FROM rest_api_deliveries
			WHERE subscription_id = ?
			ORDER BY id
			LIMIT ' . $over,
			[$row['subscription_id']]);

		cacti_log('WARNING: RESTAPI dropped the ' . $over . ' oldest events waiting for webhook subscription ' . rest_api_int($row['subscription_id']), false, 'RESTAPI');
	}
}

/**
 * Seconds to wait before trying a failing receiver again.
 *
 * @param int $failures Failures in a row before this one.
 *
 * @return int
 */
function rest_api_webhook_retry_delay(int $failures) : int {
	return min(3600, 60 * 2 ** min($failures, 6));
}

/**
 * Send waiting events until none is due or the time is up.
 *
 * Every receiver gets one request in turn, so a busy one cannot keep the
 * others waiting.
 *
 * @param int           $budget Seconds.
 * @param callable|null $sender Sends one request, for tests.
 *
 * @return int Events delivered.
 *
 * @throws RuntimeException
 */
function rest_api_webhooks_deliver(int $budget = 300, ?callable $sender = null) : int {
	$start     = time();
	$delivered = 0;
	$waiting   = 'AND (s.next_attempt IS NULL OR s.next_attempt <= NOW())
		AND EXISTS (SELECT 1 FROM rest_api_deliveries AS d WHERE d.subscription_id = s.id AND d.revision = s.revision)';

	do {
		$due = rest_api_subscriptions_live($waiting);

		foreach ($due as $row) {
			if (time() - $start >= $budget) {
				return $delivered;
			}

			// read again: a slow receiver before it leaves time to revoke its key or change it
			foreach (rest_api_subscriptions_live($waiting . ' AND s.id = ' . rest_api_int($row['id'])) as $now) {
				$delivered += rest_api_webhook_send($now, $sender ?? 'rest_api_webhook_post');
			}
		}
	} while ($due !== []);

	return $delivered;
}

/**
 * Send one request to a receiver and record how it went.
 *
 * @param RestApiRow $row    Subscription.
 * @param callable   $sender Sends the request.
 *
 * @return int Events delivered.
 *
 * @throws RuntimeException
 */
function rest_api_webhook_send(array $row, callable $sender) : int {
	$id       = rest_api_int($row['id']);
	$revision = rest_api_int($row['revision']);
	$secret   = rest_api_webhook_open(rest_api_str($row['secret']));

	if ($secret === '') {
		rest_api_subscription_disable($row, 'Its signing key cannot be read; delete it and create it again');

		return 0;
	}

	$events = rest_api_rows(db_fetch_assoc_prepared('SELECT id, payload
		FROM rest_api_deliveries
		WHERE subscription_id = ?
		AND revision = ?
		ORDER BY id
		LIMIT ' . REST_API_EVENT_BATCH,
		[$id, $revision]));

	if ($events === []) {
		return 0;
	}

	$url    = rest_api_str($row['url']);
	$error  = rest_api_webhook_url_error($url);
	$answer = ['status' => 0, 'error' => 'The address ' . $error];

	if ($error === '') {
		// put together from the stored events, so what is signed is what is sent
		$body = '{"subscription":' . json_encode('subscriptions/' . $id, JSON_UNESCAPED_SLASHES) . ',"sendTime":"' . gmdate('Y-m-d\TH:i:s\Z') . '","events":[' . implode(',', array_column($events, 'payload')) . ']}';

		/** @var array{status:int,error:string} $answer */
		$answer = $sender($url, [
			'Content-Type: application/json',
			'User-Agent: Cacti-Webhook/1.0',
			'X-Cacti-Signature-256: sha256=' . hash_hmac('sha256', $body, $secret),
		], $body);
	}

	$status = $answer['status'];
	// Only successful events need a stored copy. Failed events remain in the
	// retry queue and a manual retry must not queue a duplicate.
	$attempts = [];
	$accepted = $status >= 200 && $status < 300;

	foreach ($events as $event) {
		$attempts[] = [$id, $revision, $event['id'], $status, $accepted ? $event['payload'] : ''];
	}

	if (db_execute_prepared('INSERT INTO rest_api_delivery_history
		(subscription_id, revision, delivery_id, status, payload, attempted) VALUES '
		. implode(',', array_fill(0, count($attempts), '(?, ?, ?, ?, ?, NOW())')), array_merge(...$attempts)) === false) {
		// Losing diagnostics must not cause a second delivery of an accepted event.
		cacti_log('WARNING: RESTAPI could not record webhook delivery history', false, 'RESTAPI');
	}

	if ($accepted) {
		$ids = array_map('rest_api_int', array_column($events, 'id'));

		if (db_execute_prepared('DELETE FROM rest_api_deliveries
			WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
			$ids) === false) {
			throw new RuntimeException('delivered events could not be removed from the queue');
		}

		db_execute_prepared("UPDATE rest_api_subscriptions
			SET failures = 0, failing_since = NULL, next_attempt = NULL,
				last_attempt = NOW(), last_success = NOW(), last_status = ?, last_error = ''
			WHERE id = ?
			AND revision = ?",
			[$status, $id, $revision]);

		return count($ids);
	}

	$error = mb_substr($answer['error'] !== '' ? $answer['error'] : 'HTTP ' . $status, 0, 200);

	// tried at least every hour while it fails; after a longer pause, such as with the API off, the 24 hours start again
	if (db_execute_prepared('UPDATE rest_api_subscriptions
		SET failures = failures + 1,
			failing_since = IF(failing_since IS NULL OR last_attempt < NOW() - INTERVAL 3 HOUR, NOW(), failing_since),
			next_attempt = NOW() + INTERVAL ? SECOND, last_attempt = NOW(), last_status = ?, last_error = ?
		WHERE id = ?
		AND revision = ?',
		[rest_api_webhook_retry_delay(rest_api_int($row['failures'])), $status, $error, $id, $revision]) === false) {
		throw new RuntimeException('a failed delivery could not be recorded');
	}

	if ($status === 410) {
		rest_api_subscription_disable($row, 'The receiver answered 410 Gone');
	} elseif (!empty(db_fetch_cell_prepared('SELECT 1
		FROM rest_api_subscriptions
		WHERE id = ?
		AND failing_since < NOW() - INTERVAL 1 DAY',
		[$id]))) {
		rest_api_subscription_disable($row, 'Deliveries failed for 24 hours: ' . $error);
	}

	return 0;
}

/**
 * Send waiting events, one worker at a time.
 *
 * @param int $budget Seconds.
 *
 * @return int Events delivered.
 */
function rest_api_webhooks_worker(int $budget = 300) : int {
	if (!rest_api_webhooks_active() || !register_process_start('rest_api', 'webhooks', 0, 600)) {
		return 0;
	}

	try {
		return rest_api_webhooks_deliver($budget);
	} finally {
		unregister_process('rest_api', 'webhooks', 0, (int) getmypid());
	}
}

/**
 * Start the worker in the background.  One that finds another running ends
 * at once; what is left then waits for the next poller run.
 *
 * @return void
 */
function rest_api_webhooks_kick() : void {
	global $config;

	$php = rest_api_str(read_config_option('path_php_binary'));

	if ($php !== '' && function_exists('exec_background')) {
		exec_background($php, '-q ' . cacti_escapeshellarg($config['base_path'] . '/cli/rest_api.php') . ' --deliver-events');
	}
}

/**
 * Queue what changed and start the worker when something is due.  A failure
 * is logged, never passed on to the poller.
 *
 * @param array<string>|null $only Event names to look at, null for all.
 *
 * @return void
 */
function rest_api_webhooks_poller_bottom(?array $only = null) : void {
	try {
		rest_api_events_collect($only);

		if (rest_api_webhooks_active() && !empty(db_fetch_cell("SELECT 1
			FROM rest_api_deliveries AS d
			INNER JOIN rest_api_subscriptions AS s
			ON s.id = d.subscription_id
			AND s.revision = d.revision
			WHERE s.enabled = 'on'
			AND (s.next_attempt IS NULL OR s.next_attempt <= NOW())
			LIMIT 1"))) {
			rest_api_webhooks_kick();
		}
	} catch (Throwable $e) {
		cacti_log('WARNING: RESTAPI webhooks failed: ' . $e->getMessage(), false, 'RESTAPI');
	}
}

/**
 * Whether events are collected and sent at all.
 *
 * @return bool
 */
function rest_api_webhooks_active() : bool {
	return rest_api_str(read_config_option('api_enabled')) === 'on';
}

/**
 * Whether the host of an address may be used.  An address written in an
 * unusual form, such as 127.1, may not.  A name passes; what it resolves to
 * is checked by cacti_http() when something is sent.
 *
 * @param string $host Host from parse_url().
 *
 * @return bool
 */
function rest_api_webhook_host_allowed(string $host) : bool {
	return AddressGuard::isCanonicalHost($host) && (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false
		|| AddressGuard::safeAddresses($host, null, rest_api_setting('rest_api_webhook_private_network') === 'on') !== []);
}

/**
 * Send one request.
 *
 * @param string        $url     Address.
 * @param array<string> $headers Headers.
 * @param string        $body    JSON.
 *
 * @return array{status:int,error:string}
 */
function rest_api_webhook_post(string $url, array $headers, string $body) : array {
	$answer = cacti_http('POST', $url, [
		'body'                    => $body,
		'headers'                 => $headers,
		'timeout'                 => 10,
		'private_network_origins' => rest_api_setting('rest_api_webhook_private_network') === 'on' ? [AddressGuard::origin($url)] : [],
	]);

	return ['status' => $answer['status'], 'error' => $answer['error']];
}

/**
 * Encrypt a signing key for the database.
 *
 * @param string $secret Signing key.
 *
 * @return string
 */
function rest_api_webhook_seal(string $secret) : string {
	return cacti_encrypt_secret($secret);
}

/**
 * Decrypt a signing key.
 *
 * @param string $sealed Value from the database.
 *
 * @return string '' when it cannot be read.
 */
function rest_api_webhook_open(string $sealed) : string {
	return (string) cacti_decrypt_secret($sealed);
}

/**
 * Retry through the ordinary worker so receiver checks, signing, backoff and
 * key revocation apply. Only the original live key can request a replay.
 *
 * @param int                 $id      History id.
 * @param array<string,mixed> $body    Request.
 * @param array<string,mixed> $current Authorized attempt.
 * @param array<string,mixed> $ctx     Caller.
 *
 * @return void
 */
function rest_api_delivery_replay(int $id, array $body, array $current, array $ctx) : void {
	$user = rest_api_int($ctx['user_id']);
	$subscription = rest_api_int($current['subscription_id']);
	$row = rest_api_row(db_fetch_row_prepared("SELECT d.revision, d.status, COALESCE(q.payload, d.payload) AS payload, q.id AS pending
		FROM rest_api_delivery_history AS d
		INNER JOIN rest_api_subscriptions AS s ON s.id = d.subscription_id AND s.revision = d.revision
		LEFT JOIN rest_api_deliveries AS q ON q.id = d.delivery_id AND q.subscription_id = s.id AND q.revision = s.revision
		WHERE d.id = ? AND s.id = ? AND s.user_id = ? AND s.key_id = ? AND s.enabled = 'on'
		AND d.attempted >= NOW() - INTERVAL 1 DAY", [$id, $subscription, $user, $ctx['key_id']]));

	if (!$row) {
		throw new Rest_Api_Error(404, 'DELIVERY_NOT_FOUND', 'The delivery is no longer available to this key');
	}

	$revision = rest_api_int($row['revision']);
	$status = rest_api_int($row['status']);

	$accepted = $status >= 200 && $status < 300;

	if (!$accepted && empty($row['pending'])) {
		throw new Rest_Api_Error(409, 'DELIVERY_FINISHED', 'This attempt is no longer waiting for a retry');
	}

	$payload = rest_api_str($row['payload']);
	$event = (array) json_decode($payload, true);
	$type = rest_api_str($event['type'] ?? '');
	$name = rest_api_str($event['name'] ?? '');

	if ($type !== 'subscription.test' || $name !== 'subscriptions/' . $subscription) {
		$def = rest_api_event_types()[$type] ?? null;
		$res = $def === null ? null : rest_api_resource($def['resource'], $def['plugin']);

		if ($res === null || !rest_api_resource_allowed($res, $user, rest_api_str($ctx['scopes'])) || !str_starts_with($name, $res['path'] . '/')) {
			throw new Rest_Api_Error(403, 'PERMISSION_DENIED', 'The event resource is unavailable');
		}

		$object = substr($name, strlen($res['path']) + 1);
		rest_api_run_query($res, $user, [], [['id', 'eq', [$object]]], true);
	}

	if ($accepted) {
		// Preserve backoff for any unrelated pending deliveries.
		rest_api_deliveries_add([[$subscription, $revision, $payload]]);

		return;
	}

	// Only the latest failure for a still queued event may expedite a retry.
	$updated = db_execute_prepared('UPDATE rest_api_subscriptions AS s
		INNER JOIN rest_api_deliveries AS q ON q.subscription_id = s.id AND q.revision = s.revision
		INNER JOIN rest_api_delivery_history AS h ON h.delivery_id = q.id AND h.id = ?
		LEFT JOIN rest_api_delivery_history AS newer ON newer.delivery_id = q.id AND newer.id > h.id
		SET s.next_attempt = NULL
		WHERE s.id = ? AND s.revision = ? AND q.id = ? AND newer.id IS NULL AND s.next_attempt IS NOT NULL',
		[$id, $subscription, $revision, $row['pending']]);

	if ($updated === false) {
		throw new Rest_Api_Error(500, 'RETRY_FAILED', 'The retry could not be scheduled');
	}

	if (!db_affected_rows()) {
		throw new Rest_Api_Error(409, 'DELIVERY_FINISHED', 'The attempt is superseded or already due');
	}
}
