<?php

/**
 * @file
 * Dry-run connection test for the LMS class-list endpoint, for a single OU.
 *
 * READ-ONLY: makes one GET request per base URL tested. Does not change
 * config, groups, users or memberships.
 *
 * Builds the request URL exactly as GroupLMSUserSyncAPI::syncUsersToGroups()
 * does (base_url . public_key . '/hash/' . sha256(private_key . 'json')
 * . '/format/json/unit_id/' . OU . '/') and uses the same Guzzle options.
 *
 * Usage (from the Drupal project root):
 *   vendor/bin/drush php:script web/modules/custom/group_lms_sync/scripts/test_endpoint.php -- <OU> [options]
 *
 * Options:
 *   --base-url=URL   Base URL to test (up to and including '/key/').
 *                    Default: the new cel-dl-com04 endpoint.
 *   --compare        Also query the currently configured api_base_url and
 *                    compare the two responses.
 *   --timeout=SECS   Request timeout (default 60; live sync uses 300).
 *   --dump           Print the decoded response body.
 *   --show-secrets   Print full URLs, including the key and hash.
 *   --verify[=PATH]  Verify the TLS certificate. Without PATH, use the
 *                    system CA store; with PATH, use that CA bundle file.
 *                    Default: off, matching the live sync ('verify' => FALSE).
 *
 * Exit code: 0 if every tested endpoint returned HTTP 200 with valid JSON,
 * 1 otherwise.
 */

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;

const GLS_NEW_BASE_URL = 'https://cel-dl-com04.private.uwaterloo.ca:8000/api/1.0/users/roles/unit_id/get/key/';

// ---------------------------------------------------------------------------
// Parse arguments ($extra is provided by drush php:script).
// ---------------------------------------------------------------------------
$args = $extra ?? [];
$ou = NULL;
$opts = [
  'base-url' => GLS_NEW_BASE_URL,
  'compare' => FALSE,
  'timeout' => 60,
  'dump' => FALSE,
  'show-secrets' => FALSE,
  'verify' => FALSE,
];
foreach ($args as $arg) {
  if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
    if (!array_key_exists($m[1], $opts)) {
      fwrite(STDERR, "Unknown option: --{$m[1]}\n");
      exit(1);
    }
    $opts[$m[1]] = isset($m[2]) ? $m[2] : TRUE;
  }
  elseif ($ou === NULL) {
    $ou = trim($arg);
  }
}

if ($ou === NULL || $ou === '') {
  fwrite(STDERR, "Usage: drush php:script " . __FILE__ . " -- <OU> [--base-url=URL] [--compare] [--timeout=SECS] [--dump] [--show-secrets] [--verify[=CA_FILE]]\n");
  exit(1);
}

if (is_string($opts['verify']) && !is_readable($opts['verify'])) {
  fwrite(STDERR, "ERROR: CA bundle not readable: {$opts['verify']}\n");
  exit(1);
}

// ---------------------------------------------------------------------------
// Load settings + keys the same way the sync does.
// ---------------------------------------------------------------------------
$config = \Drupal::config('group_lms_user_sync.settings');
$current_base_url = (string) $config->get('api_base_url');
$key_repo = \Drupal::service('key.repository');
$public_entity = $key_repo->getKey((string) $config->get('api_public_key'));
$private_entity = $key_repo->getKey((string) $config->get('api_private_key'));

if (!$public_entity || !$private_entity) {
  fwrite(STDERR, "ERROR: API keys not found in Key module (public: '{$config->get('api_public_key')}', private: '{$config->get('api_private_key')}').\n");
  exit(1);
}
$public_key = $public_entity->getKeyValue();
$private_key = $private_entity->getKeyValue();
if (empty($public_key) || empty($private_key)) {
  fwrite(STDERR, "ERROR: API key values are empty.\n");
  exit(1);
}
$hash = hash('sha256', $private_key . 'json');

$mask = function (string $s) use ($opts): string {
  if ($opts['show-secrets'] || strlen($s) <= 8) {
    return $opts['show-secrets'] ? $s : '****';
  }
  return substr($s, 0, 4) . '…' . substr($s, -4);
};

$build_url = function (string $base) use ($public_key, $hash, $ou): string {
  return $base . $public_key . '/hash/' . $hash . '/format/json/unit_id/' . $ou . '/';
};

$display_url = function (string $base) use ($public_key, $hash, $ou, $mask): string {
  return $base . $mask($public_key) . '/hash/' . $mask($hash) . '/format/json/unit_id/' . $ou . '/';
};

// ---------------------------------------------------------------------------
// Test one endpoint.
// ---------------------------------------------------------------------------
// Error messages from Guzzle include the full URL: mask the key and hash.
$scrub = function (string $msg) use ($public_key, $hash, $mask): string {
  return str_replace([$public_key, $hash], [$mask($public_key), $mask($hash)], $msg);
};

$test = function (string $label, string $base) use ($build_url, $display_url, $scrub, $opts): array {
  $result = ['ok' => FALSE, 'users' => []];
  echo "\n=== {$label} ===\n";
  echo "URL:  " . $display_url($base) . "\n";

  // DNS + TCP pre-checks give clearer errors than a Guzzle timeout,
  // especially for the private.uwaterloo.ca host.
  $parts = parse_url($base);
  $host = $parts['host'] ?? '';
  $port = $parts['port'] ?? (($parts['scheme'] ?? 'https') === 'https' ? 443 : 80);
  $ips = gethostbynamel($host);
  if ($ips === FALSE) {
    echo "DNS:  FAIL - {$host} does not resolve from this server\n";
    return $result;
  }
  echo "DNS:  {$host} -> " . implode(', ', $ips) . "\n";

  $t = microtime(TRUE);
  $sock = @fsockopen($host, $port, $errno, $errstr, 10);
  if (!$sock) {
    echo "TCP:  FAIL - cannot open {$host}:{$port} ({$errno}: {$errstr}). Check firewall/VPN.\n";
    return $result;
  }
  fclose($sock);
  printf("TCP:  %s:%d reachable (%.0f ms)\n", $host, $port, (microtime(TRUE) - $t) * 1000);

  echo "TLS:  certificate verification " . ($opts['verify'] === FALSE
    ? "OFF (same as live sync)"
    : "ON (" . ($opts['verify'] === TRUE ? 'system CA store' : $opts['verify']) . ")") . "\n";

  // Same request options as GroupLMSUserSyncAPI::fetchClassListWithRetry(),
  // except 'verify', which follows --verify.
  $client = \Drupal::httpClient();
  $t = microtime(TRUE);
  try {
    $response = $client->get($build_url($base), [
      'http_errors' => TRUE,
      'verify' => $opts['verify'],
      'timeout' => (int) $opts['timeout'],
      'connect_timeout' => 30,
      'headers' => [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
      ],
    ]);
  }
  catch (ConnectException $e) {
    echo "HTTP: FAIL - connection error: " . $scrub($e->getMessage()) . "\n";
    return $result;
  }
  catch (RequestException $e) {
    $code = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 'n/a';
    echo "HTTP: FAIL - status {$code}: " . $scrub($e->getMessage()) . "\n";
    if ($e->hasResponse()) {
      echo "Body (first 500 chars):\n" . substr((string) $e->getResponse()->getBody(), 0, 500) . "\n";
    }
    return $result;
  }
  $elapsed = (microtime(TRUE) - $t) * 1000;

  $body = (string) $response->getBody();
  printf("HTTP: %d %s (%.0f ms, %d bytes, Content-Type: %s)\n",
    $response->getStatusCode(), $response->getReasonPhrase(), $elapsed,
    strlen($body), $response->getHeaderLine('Content-Type') ?: 'n/a');

  $data = json_decode($body);
  if (json_last_error() !== JSON_ERROR_NONE) {
    echo "JSON: FAIL - " . json_last_error_msg() . "\n";
    echo "Body (first 500 chars):\n" . substr($body, 0, 500) . "\n";
    return $result;
  }

  // Walk the structure the sync expects: groupings -> accounts.
  $roles = [];
  $groupings = 0;
  $malformed = 0;
  if (is_array($data) || is_object($data)) {
    foreach ($data as $grouping) {
      $groupings++;
      if (!is_array($grouping) && !is_object($grouping)) {
        $malformed++;
        continue;
      }
      foreach ($grouping as $account) {
        if (!is_object($account) || !isset($account->username)) {
          $malformed++;
          continue;
        }
        $role = $account->role->id ?? 'none';
        $roles[$role] = ($roles[$role] ?? 0) + 1;
        $result['users'][$account->username] = $role;
        $result['accounts'][] = [
          'id' => (string) ($account->id ?? ''),
          'user_id' => (string) ($account->user_id ?? ''),
          'username' => (string) $account->username,
          'display_name' => (string) ($account->display_name ?? ''),
          'role' => (string) $role,
        ];
      }
    }
  }

  echo "JSON: valid - {$groupings} grouping(s), " . count($result['users']) . " account(s)";
  echo $malformed ? ", {$malformed} unexpected item(s)\n" : "\n";
  if ($roles) {
    ksort($roles);
    echo "Roles (LMS role id => count): " . implode(', ', array_map(fn($k, $v) => "{$k} => {$v}", array_keys($roles), $roles)) . "\n";
  }
  if (!empty($result['accounts'])) {
    $rows = $result['accounts'];
    usort($rows, fn($a, $b) => strcmp($a['username'], $b['username']));
    $cols = ['id' => 'ID', 'user_id' => 'USER_ID', 'username' => 'USERNAME', 'role' => 'ROLE', 'display_name' => 'DISPLAY NAME'];
    $w = [];
    foreach ($cols as $k => $h) {
      $w[$k] = max(mb_strlen($h), ...array_map(fn($r) => mb_strlen($r[$k]), $rows));
    }
    $line = fn(array $r) => '  ' . implode('  ', array_map(
      fn($k) => $r[$k] . str_repeat(' ', $w[$k] - mb_strlen($r[$k])), array_keys($cols))) . "\n";
    echo "Accounts:\n" . rtrim($line($cols)) . "\n";
    foreach ($rows as $r) {
      echo rtrim($line($r)) . "\n";
    }
  }
  if ($opts['dump']) {
    echo "Body:\n" . json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
  }

  $result['ok'] = TRUE;
  return $result;
};

// ---------------------------------------------------------------------------
// Run.
// ---------------------------------------------------------------------------
echo "Group LMS Sync endpoint dry-run - OU {$ou}\n";
echo "Configured api_base_url: {$current_base_url}\n";

$new = $test('Candidate endpoint', $opts['base-url']);
$all_ok = $new['ok'];

if ($opts['compare']) {
  $old = $test('Current (configured) endpoint', $current_base_url);
  $all_ok = $all_ok && $old['ok'];

  if ($new['ok'] && $old['ok']) {
    echo "\n=== Comparison ===\n";
    $only_new = array_diff_key($new['users'], $old['users']);
    $only_old = array_diff_key($old['users'], $new['users']);
    $role_diff = [];
    foreach (array_intersect_key($new['users'], $old['users']) as $u => $r) {
      if ((string) $r !== (string) $old['users'][$u]) {
        $role_diff[$u] = "{$old['users'][$u]} -> {$r}";
      }
    }
    if (!$only_new && !$only_old && !$role_diff) {
      echo "IDENTICAL: same " . count($new['users']) . " account(s) and roles on both endpoints.\n";
    }
    else {
      echo "DIFFERENT:\n";
      echo "  Only on candidate: " . ($only_new ? implode(', ', array_keys($only_new)) : 'none') . "\n";
      echo "  Only on current:   " . ($only_old ? implode(', ', array_keys($only_old)) : 'none') . "\n";
      echo "  Role changes:      " . ($role_diff ? implode(', ', array_map(fn($u, $d) => "{$u} ({$d})", array_keys($role_diff), $role_diff)) : 'none') . "\n";
    }
  }
}

echo "\n" . ($all_ok ? "RESULT: OK" : "RESULT: FAILED") . "\n";
// Only exit() on failure: Drush warns "terminated abnormally" on any exit().
if (!$all_ok) {
  exit(1);
}
