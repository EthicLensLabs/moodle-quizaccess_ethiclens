<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace quizaccess_ethiclens;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filelib.php');

/**
 * API client for EthicLens Platform communication.
 *
 * Implements the dual token system (API v2):
 * - registration_token (reg_xxx): Demo mode, limited sessions
 * - api_token (pa_xxx): Production mode, full access after claim
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */
class api_client {
    /** @var string Default API base URL (production) */
    const DEFAULT_API_URL = 'https://api.pro.ethiclens.com';

    /** @var string Default frontend URL (production) */
    const DEFAULT_FRONTEND_URL = 'https://app.pro.ethiclens.com';

    /** @var string Default portal URL (production) */
    const DEFAULT_PORTAL_URL = 'https://api.pro.ethiclens.com/portal';


    /** @var int HTTP timeout in seconds */
    const TIMEOUT = 30;

    /**
     * @var int HTTP timeout (seconds) for the best-effort student-finish call.
     *
     * `finish_student_session` runs synchronously inside Moodle's
     * `attempt_submitted` observer, so it must never hold the student's submit
     * open: a slow or degraded backend may not delay the perceived submit by
     * more than this. The call is best-effort (the backend completes
     * server-side even if this client stops waiting), so a bounded timeout only
     * caps the wait; the session window/lease is the safety net. See ADR-0021.
     */
    const FINISH_TIMEOUT = 5;

    /** @var int Max run keys per /sessions/runs-status/ batch (ADR-0023 §7). */
    const RUNS_STATUS_MAX_KEYS = 200;

    /**
     * @var int Fallback per-session student cap when the platform value has
     * never been fetched. Kept in sync with the backend default
     * (`ETHICLENS_MAX_STUDENT_PARTICIPANTS_PER_RUN`). See ADR-0025.
     */
    const DEFAULT_MAX_STUDENT_PARTICIPANTS_PER_RUN = 30;

    /** @var int How long a fetched SDK build id is considered fresh (seconds). */
    const SDK_BUILD_ID_TTL_SECONDS = 60;

    /** @var int How long a failed build-info fetch is negatively cached (seconds). */
    const SDK_BUILD_ID_NEGATIVE_TTL_SECONDS = 30;

    /** @var int Timeout for the SDK build-info manifest fetch (seconds). */
    const SDK_BUILD_ID_TIMEOUT = 3;

    /**
     * Response fields allowed through from POST /sessions/start/ to the browser.
     *
     * The AMD consumes them via ajax_start_session.php. `consumption_type` is
     * required because practice is reported as mode `demo` and only
     * distinguished by `consumption_type` (end-of-session message).
     *
     * @var string[]
     */
    const START_RESPONSE_FIELDS = [
        'livekit_token',
        'ws_url',
        'room_name',
        'run_id',
        'block_id',
        'mode',
        'consumption_type',
        'max_duration',
        'preflight_lease_seconds',
        'mobile_token',
        'mobile_code',
    ];

    /** @var \curl|null Optional mocked curl instance for testing */
    private static $mockcurl = null;

    /** @var \cache|null|false Cached MUC instance for i18n metadata. */
    private static $i18nmuc = null;

    /**
     * Return i18n strings for a given namespace prefix in active Moodle language.
     *
     * For 'sdk', 'mobile', 'proctor': filters keys starting with `{prefix}_` and converts
     * underscores to dots for canonical runtime keys (e.g. `sdk_foo_bar` -> `sdk.foo.bar`).
     *
     * For 'plugin': excludes keys starting with `sdk_`, `mobile_`, `proctor_` and prepends
     * `plugin.` prefix (e.g. `preflight_title` -> `plugin.preflight.title`).
     *
     * @param string $prefix Namespace prefix: 'sdk', 'mobile', 'proctor', or 'plugin'.
     * @return array<string, string> Runtime-keyed strings sorted alphabetically.
     */
    private static function get_i18n_strings(string $prefix): array {
        $lang = current_language();
        $componentstrings = get_string_manager()->load_component_strings(
            'quizaccess_ethiclens',
            $lang
        );

        $result = [];

        if ($prefix === 'plugin') {
            foreach ($componentstrings as $key => $value) {
                if (
                    strpos($key, 'sdk_') === 0
                    || strpos($key, 'mobile_') === 0
                    || strpos($key, 'proctor_') === 0
                ) {
                    continue;
                }

                $runtimekey = 'plugin.' . str_replace('_', '.', $key);
                $result[$runtimekey] = $value;
            }
        } else {
            $filter = $prefix . '_';
            foreach ($componentstrings as $key => $value) {
                if (strpos($key, $filter) !== 0) {
                    continue;
                }

                $runtimekey = str_replace('_', '.', $key);
                $result[$runtimekey] = $value;
            }
        }

        ksort($result);

        return $result;
    }

    /** @var array Static cache for i18n metadata keyed by MUC cache key. */
    private static $i18ncache = [];

    /**
     * Build the MUC cache key for i18n metadata.
     *
     * Includes prefix, language, plugin version and Moodle language revision.
     *
     * This invalidates naturally after plugin upgrades and when language
     * customizations are changed through Moodle UI (langrev bump).
     *
     * @param string $prefix Namespace prefix: 'sdk', 'mobile', 'proctor', or 'plugin'.
     * @return string
     */
    private static function get_i18n_cache_key(string $prefix): string {
        $pluginversion = (string) (get_config('quizaccess_ethiclens', 'version') ?: '0');
        $language = (string) current_language();
        $langrevision = (string) get_string_manager()->get_revision();

        $prefixpart = preg_replace('/[^a-zA-Z0-9_]/', '_', $prefix) ?: 'prefix';
        $languagepart = preg_replace('/[^a-zA-Z0-9_]/', '_', $language) ?: 'lang';
        $versionpart = preg_replace('/[^a-zA-Z0-9_]/', '_', $pluginversion) ?: 'version';
        $langrevisionpart = preg_replace('/[^a-zA-Z0-9_]/', '_', $langrevision) ?: 'langrev';

        return $prefixpart . '_' . $languagepart . '_' . $versionpart . '_' . $langrevisionpart;
    }

    /**
     * Get MUC cache definition used for i18n metadata.
     *
     * @return \cache|null
     */
    private static function get_i18n_muc_cache(): ?\cache {
        if (self::$i18nmuc === false) {
            return null;
        }

        if (self::$i18nmuc instanceof \cache) {
            return self::$i18nmuc;
        }

        try {
            self::$i18nmuc = \cache::make('quizaccess_ethiclens', 'i18n_metadata');
        } catch (\Throwable $exception) {
            self::$i18nmuc = false;
            return null;
        }

        return self::$i18nmuc;
    }

    /**
     * Validate cached i18n metadata structure before using it.
     *
     * @param mixed $metadata Cached value.
     * @return bool
     */
    private static function is_valid_i18n_metadata($metadata): bool {
        if (!is_array($metadata) || !isset($metadata['hash']) || !isset($metadata['payload'])) {
            return false;
        }

        if (!is_string($metadata['hash']) || !is_array($metadata['payload'])) {
            return false;
        }

        if (!isset($metadata['payload']['locale']) || !isset($metadata['payload']['strings'])) {
            return false;
        }

        return is_string($metadata['payload']['locale']) && is_array($metadata['payload']['strings']);
    }

    /**
     * Reset request-local i18n metadata cache.
     *
     * Exposed for PHPUnit so tests can simulate independent requests.
     *
     * @return void
     */
    public static function reset_i18n_request_cache(): void {
        self::$i18ncache = [];
        self::$i18nmuc = null;
    }

    /**
     * Build deterministic hash + payload metadata for an i18n namespace.
     *
     * Lookup order:
     * 1) Request-local static cache.
     * 2) MUC application cache (`i18n_metadata`).
     * 3) Rebuild from language strings and persist in both caches.
     *
     * @param string $prefix Namespace prefix: 'sdk', 'mobile', 'proctor', or 'plugin'.
     * @return array{hash: string, payload: array{locale: string, strings: array<string, string>}}
     */
    private static function get_i18n_metadata(string $prefix): array {
        $cachekey = self::get_i18n_cache_key($prefix);
        if (isset(self::$i18ncache[$cachekey])) {
            return self::$i18ncache[$cachekey];
        }

        $muccache = self::get_i18n_muc_cache();
        if ($muccache !== null) {
            $cachedmetadata = $muccache->get($cachekey);
            if (self::is_valid_i18n_metadata($cachedmetadata)) {
                self::$i18ncache[$cachekey] = $cachedmetadata;
                return $cachedmetadata;
            }
        }

        $payload = [
            'locale' => current_language(),
            'strings' => self::get_i18n_strings($prefix),
        ];
        $canonical = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $result = [
            'hash' => hash('sha256', $canonical ?: ''),
            'payload' => $payload,
        ];

        self::$i18ncache[$cachekey] = $result;

        if ($muccache !== null) {
            $muccache->set($cachekey, $result);
        }

        return $result;
    }

    /**
     * Return SDK i18n payload for direct browser bootstrap.
     *
     * @return array{locale: string, strings: array<string, string>}
     */
    public static function get_sdk_i18n_payload(): array {
        return self::get_i18n_metadata('sdk')['payload'];
    }

    /**
     * Set a mocked curl instance for unit testing.
     *
     * @param \curl|null $curl
     */
    public static function set_mock_curl(?\curl $curl = null): void {
        self::$mockcurl = $curl;
    }

    /**
     * Get the configured API base URL.
     *
     * @return string
     */
    public static function get_api_url(): string {
        $url = get_config('quizaccess_ethiclens', 'api_url');
        if (!empty($url)) {
            return rtrim($url, '/');
        }
        return self::DEFAULT_API_URL;
    }

    /**
     * Get the configured frontend URL.
     *
     * Used to derive the SDK script URL and browser-facing backend URL.
     * In staging/production, this is separate from the API URL (e.g.,
     * API at api.pro.ethiclens.com, frontend at app.pro.ethiclens.com).
     *
     * @return string
     */
    public static function get_frontend_url(): string {
        $url = get_config('quizaccess_ethiclens', 'frontend_url');
        if (!empty($url)) {
            return rtrim($url, '/');
        }
        return self::DEFAULT_FRONTEND_URL;
    }

    /**
     * Get the current SDK build id for cache-busting the SDK URL.
     *
     * Fetches `/sdk/build-info.json` from the configured frontend URL and
     * caches the result for a short TTL (60s). The build id changes on every
     * SDK build, so `rule.php` appends `?v=<buildId>` and browsers re-fetch
     * the freshly rebuilt bundle WITHOUT needing a plugin release (decoupled
     * SDK/AMD workflow).
     *
     * Falls back to `''` when the frontend is unreachable or the manifest is
     * missing/invalid; the SDK URL is then served without a version query.
     *
     * @return string SDK build id (e.g. "2026-09-15T18:00:00.000Z.abc1234") or ''.
     */
    public static function get_sdk_build_id(): string {
        $cache = self::get_i18n_muc_cache();
        $cachekey = 'sdk_build_id';

        if ($cache !== null) {
            $cached = $cache->get($cachekey);
            if (
                is_array($cached)
                && isset($cached['buildid'], $cached['fetched'])
                && is_string($cached['buildid'])
            ) {
                // Positive results live longer than negatives (a failed fetch
                // is cached briefly so a degraded frontend does not stall every
                // render with a blocking request).
                $ttl = $cached['buildid'] !== ''
                    ? self::SDK_BUILD_ID_TTL_SECONDS
                    : self::SDK_BUILD_ID_NEGATIVE_TTL_SECONDS;
                if ((time() - (int) $cached['fetched']) < $ttl) {
                    return $cached['buildid'];
                }
            }
        }

        $frontendurl = self::get_frontend_url();
        if ($frontendurl === '') {
            return '';
        }

        $buildid = '';
        try {
            $curl = self::$mockcurl ?: new \curl();
            $curl->setopt([
                'CURLOPT_TIMEOUT' => self::SDK_BUILD_ID_TIMEOUT,
                'CURLOPT_RETURNTRANSFER' => true,
            ]);
            $response = $curl->get($frontendurl . '/sdk/build-info.json');
            $decoded = json_decode((string) $response, true);
            if (is_array($decoded) && is_string($decoded['version'] ?? null) && $decoded['version'] !== '') {
                $buildid = $decoded['version'];
            }
        } catch (\Throwable $exception) {
            // Frontend unreachable or malformed manifest; fall back to no query.
            debugging(
                'EthicLens: SDK build-info fetch failed: ' . $exception->getMessage(),
                DEBUG_DEVELOPER
            );
        }

        if ($cache !== null) {
            // Cache positive AND negative results (negatives with a short TTL).
            $cache->set($cachekey, ['buildid' => $buildid, 'fetched' => time()]);
        }
        return $buildid;
    }

    /**
     * Get the configured portal URL.
     *
     * Used in admin instructions where users link this Moodle instance to
     * their EthicLens organization.
     *
     * @return string
     */
    public static function get_portal_url(): string {
        $url = get_config('quizaccess_ethiclens', 'portal_url');
        if (!empty($url)) {
            return rtrim($url, '/');
        }
        return self::DEFAULT_PORTAL_URL;
    }

    /**
     * Get the stored registration token (demo mode).
     *
     * @return string|null Token starting with reg_xxx or null if not registered
     */
    public static function get_registration_token(): ?string {
        $token = get_config('quizaccess_ethiclens', 'registration_token');
        return !empty($token) ? $token : null;
    }

    /**
     * Get the stored production token (full access).
     *
     * @return string|null Token starting with pa_xxx or null if not claimed
     */
    public static function get_production_token(): ?string {
        $token = get_config('quizaccess_ethiclens', 'api_token');
        return !empty($token) ? $token : null;
    }

    /**
     * Get the active token (production if available, otherwise registration).
     *
     * @return string|null The best available token
     */
    public static function get_active_token(): ?string {
        // Prefer production token if available.
        $production = self::get_production_token();
        if ($production) {
            return $production;
        }
        return self::get_registration_token();
    }

    /**
     * Get the type of the active token.
     *
     * @return string|null 'production', 'registration', or null
     */
    public static function get_active_token_type(): ?string {
        if (self::get_production_token()) {
            return 'production';
        }
        if (self::get_registration_token()) {
            return 'registration';
        }
        return null;
    }

    /**
     * Check if the instance is registered (has registration token).
     *
     * @return bool
     */
    public static function is_registered(): bool {
        return self::get_registration_token() !== null;
    }

    /**
     * Check if the instance is claimed (linked to an organization, has production token).
     *
     * @return bool
     */
    public static function is_claimed(): bool {
        return self::get_production_token() !== null;
    }

    /**
     * Alias for is_claimed() - for backward compatibility.
     *
     * @return bool
     */
    public static function is_verified(): bool {
        return self::is_claimed();
    }

    /**
     * Get the stored support ID (SU-XXXXXXXX).
     *
     * @return string|null Support ID or null if not yet received from API
     */
    public static function get_support_id(): ?string {
        $id = get_config('quizaccess_ethiclens', 'support_id');
        return !empty($id) ? $id : null;
    }

    /**
     * Register this Moodle instance with the EthicLens platform.
     *
     * Called automatically on plugin install/upgrade.
     * Returns registration_token for demo mode (limited sessions).
     *
     * API v2: Response format:
     * {
     *   "token": "reg_xxx",
     *   "token_type": "registration",
     *   "mode": "demo",
     *   "max_demo_session_duration": 120,
     *   "message": "..."
     * }
     *
     * @return array{success: bool, registration_token?: string, error?: string}
     */
    public static function register_instance(): array {
        global $CFG;

        $moodleversion = $CFG->release ?? $CFG->version;
        $pluginversion = get_config('quizaccess_ethiclens', 'version') ?: '0.0.0';

        $data = [
            'site_identifier' => $CFG->siteidentifier,
            'wwwroot' => $CFG->wwwroot,
            'moodle_version' => $moodleversion,
            'plugin_version' => $pluginversion,
        ];

        $response = self::request('POST', '/api/v1/instances/register/', $data);

        if ($response['success'] && !empty($response['data']['token'])) {
            $token = $response['data']['token'];
            $tokentype = $response['data']['token_type'] ?? 'registration';

            // Store registration token.
            set_config('registration_token', $token, 'quizaccess_ethiclens');
            set_config('token_type', $tokentype, 'quizaccess_ethiclens');
            set_config('mode', $response['data']['mode'] ?? 'demo', 'quizaccess_ethiclens');
            $maxdemo = $response['data']['max_demo_session_duration'] ?? 120;
            set_config('max_demo_session_duration', $maxdemo, 'quizaccess_ethiclens');

            if (isset($response['data']['max_student_participants_per_run'])) {
                set_config(
                    'max_student_participants_per_run',
                    (int) $response['data']['max_student_participants_per_run'],
                    'quizaccess_ethiclens'
                );
            }

            // Store support ID if provided.
            if (!empty($response['data']['support_id'])) {
                set_config('support_id', $response['data']['support_id'], 'quizaccess_ethiclens');
            }

            // Store monthly_free_credits if provided (configurable on the platform).
            if (isset($response['data']['monthly_free_credits'])) {
                set_config('monthly_free_credits', (int) $response['data']['monthly_free_credits'], 'quizaccess_ethiclens');
            }

            return [
                'success' => true,
                'registration_token' => $token,
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Unknown error during registration',
        ];
    }

    /**
     * Claim this instance using a claim code from the portal.
     *
     * Links this Moodle instance to a EthicLens organization.
     * Returns api_token (production token) on success.
     *
     * API v2: Request format:
     * {
     *   "claim_code": "ABC123",
     *   "site_identifier": "uuid-from-moodle"
     * }
     *
     * Response format:
     * {
     *   "token": "pa_xxx",
     *   "token_type": "production",
     *   "mode": "production",
     *   "quota": {...}
     * }
     *
     * @param string $code The claim code (e.g., "ABC123")
     * @return array{success: bool, error?: string}
     */
    public static function claim_instance(string $code): array {
        global $CFG;

        // Must be registered first (have registration_token).
        if (!self::is_registered()) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Please register first.',
            ];
        }

        // Get Moodle site name (shortname preferred, fallback to fullname).
        // Note: site name lives in $SITE, not $CFG.
        $site = get_site();
        $sitename = $site->shortname ?? $site->fullname ?? '';

        $data = [
            'claim_code' => strtoupper(trim($code)),
            'site_identifier' => $CFG->siteidentifier,
            'wwwroot' => $CFG->wwwroot,
            'site_name' => $sitename,
        ];

        // Claim doesn't require authentication - the claim code IS the auth.
        $response = self::request('POST', '/api/v1/instances/claim/', $data);

        if ($response['success'] && !empty($response['data']['token'])) {
            $token = $response['data']['token'];

            // Store production token.
            set_config('api_token', $token, 'quizaccess_ethiclens');
            set_config('token_type', 'production', 'quizaccess_ethiclens');
            set_config('mode', 'production', 'quizaccess_ethiclens');

            // Store support ID if provided.
            if (!empty($response['data']['support_id'])) {
                set_config('support_id', $response['data']['support_id'], 'quizaccess_ethiclens');
            }

            // Store organization info if provided.
            if (!empty($response['data']['organization'])) {
                $org = $response['data']['organization'];
                set_config('organization_name', $org['name'] ?? '', 'quizaccess_ethiclens');
            }

            // Store quota info if provided.
            if (!empty($response['data']['quota'])) {
                $quota = $response['data']['quota'];
                set_config('quota_monthly_limit', $quota['monthly_limit'] ?? 0, 'quizaccess_ethiclens');
                set_config('quota_monthly_remaining', $quota['monthly_remaining'] ?? 0, 'quizaccess_ethiclens');
            }

            return ['success' => true];
        }

        // Handle specific error codes.
        $error = $response['error'] ?? 'Unknown error';
        $httpcode = $response['http_code'] ?? 0;

        if ($httpcode === 409) {
            $error = 'This Moodle instance is already linked to another organization.';
        } else if ($httpcode === 403) {
            $error = 'Email not verified. Please verify your email in the EthicLens portal first.';
        } else if ($httpcode === 404) {
            $error = 'Invalid or expired claim code.';
        }

        return [
            'success' => false,
            'error' => $error,
        ];
    }

    /**
     * Get the linked organization name (if claimed).
     *
     * @return string|null
     */
    public static function get_organization_name(): ?string {
        $name = get_config('quizaccess_ethiclens', 'organization_name');
        return !empty($name) ? $name : null;
    }

    /**
     * Get the linked account email (legacy - for backward compatibility).
     *
     * @return string|null
     */
    public static function get_account_email(): ?string {
        // In v2, we store organization name instead of email.
        return self::get_organization_name();
    }

    /**
     * Refresh status from the EthicLens API.
     *
     * Fetches current status, quota information, and updates local config.
     *
     * API v2: Response varies by token type:
     * - registration_token: Basic demo info
     * - api_token: Full status with quota and domains
     *
     * @return array{success: bool, data?: array, error?: string}
     */
    public static function refresh_status(): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Please register first.',
            ];
        }

        $response = self::request('GET', '/api/v1/instances/status/', null, $token);

        // Handle 401: token is no longer valid (e.g. org removed and token regenerated).
        // This is NOT a connection error — the cleanup succeeds and the plugin reverts to demo mode.
        // We return success=true with a warning so manage.php renders the claim form immediately.
        if (!$response['success'] && ($response['http_code'] ?? 0) === 401) {
            // Clear production token and revert to demo mode.
            set_config('api_token', '', 'quizaccess_ethiclens');
            set_config('token_type', 'registration', 'quizaccess_ethiclens');
            set_config('mode', 'demo', 'quizaccess_ethiclens');
            set_config('organization_name', '', 'quizaccess_ethiclens');
            set_config('quota_monthly_used', 0, 'quizaccess_ethiclens');
            set_config('quota_monthly_limit', 0, 'quizaccess_ethiclens');
            set_config('quota_monthly_remaining', 0, 'quizaccess_ethiclens');
            set_config('quota_purchased_remaining', 0, 'quizaccess_ethiclens');
            set_config('quota_resets_at', '', 'quizaccess_ethiclens');
            set_config('last_status_refresh', time(), 'quizaccess_ethiclens');

            return [
                'success' => true,
                'warning' => get_string('error_token_revoked', 'quizaccess_ethiclens'),
            ];
        }

        if ($response['success'] && !empty($response['data'])) {
            $data = $response['data'];

            // Update token type.
            $tokentype = $data['token_type'] ?? 'registration';
            set_config('token_type', $tokentype, 'quizaccess_ethiclens');
            set_config('mode', $data['mode'] ?? 'demo', 'quizaccess_ethiclens');

            // Store support ID if provided.
            if (!empty($data['support_id'])) {
                set_config('support_id', $data['support_id'], 'quizaccess_ethiclens');
            }

            // Update based on response type.
            $orphaned = false;
            if ($tokentype === 'production' && ($data['mode'] ?? '') === 'demo') {
                // Orphaned state: production token but org was removed server-side.
                // Clear production token and revert to demo mode.
                $orphaned = true;
                set_config('api_token', '', 'quizaccess_ethiclens');
                set_config('token_type', 'registration', 'quizaccess_ethiclens');
                set_config('mode', 'demo', 'quizaccess_ethiclens');
                set_config('organization_name', '', 'quizaccess_ethiclens');
                set_config('quota_monthly_used', 0, 'quizaccess_ethiclens');
                set_config('quota_monthly_limit', 0, 'quizaccess_ethiclens');
                set_config('quota_monthly_remaining', 0, 'quizaccess_ethiclens');
                set_config('quota_purchased_remaining', 0, 'quizaccess_ethiclens');
                set_config('quota_resets_at', '', 'quizaccess_ethiclens');
                set_config('max_demo_session_duration', $data['max_demo_session_duration'] ?? 120, 'quizaccess_ethiclens');
            } else if ($tokentype === 'production') {
                // Full status with quota and organization.
                if (!empty($data['organization'])) {
                    set_config('organization_name', $data['organization']['name'] ?? '', 'quizaccess_ethiclens');
                }

                if (!empty($data['quota'])) {
                    $quota = $data['quota'];
                    set_config('quota_monthly_used', $quota['monthly_used'] ?? 0, 'quizaccess_ethiclens');
                    set_config('quota_monthly_limit', $quota['monthly_limit'] ?? 0, 'quizaccess_ethiclens');
                    set_config('quota_monthly_remaining', $quota['monthly_remaining'] ?? 0, 'quizaccess_ethiclens');
                    set_config('quota_purchased_remaining', $quota['purchased_remaining'] ?? 0, 'quizaccess_ethiclens');
                    set_config('quota_resets_at', $quota['expires_at'] ?? '', 'quizaccess_ethiclens');
                }
            } else {
                // Demo mode - limited info.
                set_config('max_demo_session_duration', $data['max_demo_session_duration'] ?? 120, 'quizaccess_ethiclens');
            }

            // Store monthly_free_credits if provided (available in both demo and production responses).
            if (isset($data['monthly_free_credits'])) {
                set_config('monthly_free_credits', (int) $data['monthly_free_credits'], 'quizaccess_ethiclens');
            } else if (!empty($data['quota']['monthly_limit'])) {
                // Fallback: derive from quota.monthly_limit for production responses.
                set_config('monthly_free_credits', (int) $data['quota']['monthly_limit'], 'quizaccess_ethiclens');
            }

            // Store the effective per-session student cap (ADR-0025). Present
            // in every token branch, so a single store after the switch covers
            // demo, orphaned and production responses.
            if (isset($data['max_student_participants_per_run'])) {
                set_config(
                    'max_student_participants_per_run',
                    (int) $data['max_student_participants_per_run'],
                    'quizaccess_ethiclens'
                );
            }

            // Store last refresh time.
            set_config('last_status_refresh', time(), 'quizaccess_ethiclens');

            $result = [
                'success' => true,
                'data' => $data,
            ];
            if ($orphaned) {
                $result['warning'] = get_string('error_token_revoked', 'quizaccess_ethiclens');
            }
            return $result;
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Failed to refresh status',
        ];
    }

    /**
     * Get cached quota information.
     *
     * @return array|null
     */
    public static function get_quota_info(): ?array {
        $lastrefresh = get_config('quizaccess_ethiclens', 'last_status_refresh');
        if (empty($lastrefresh)) {
            return null;
        }

        // Only return quota if we have production token.
        if (!self::is_claimed()) {
            return null;
        }

        return [
            'monthly_used' => (int) get_config('quizaccess_ethiclens', 'quota_monthly_used'),
            'monthly_limit' => (int) get_config('quizaccess_ethiclens', 'quota_monthly_limit'),
            'monthly_remaining' => (int) get_config('quizaccess_ethiclens', 'quota_monthly_remaining'),
            'purchased_remaining' => (int) get_config('quizaccess_ethiclens', 'quota_purchased_remaining'),
            'resets_at' => get_config('quizaccess_ethiclens', 'quota_resets_at'),
            'last_refresh' => (int) $lastrefresh,
        ];
    }

    /**
     * Get the current mode ('demo' or 'production').
     *
     * @return string
     */
    public static function get_mode(): string {
        if (self::is_claimed()) {
            return 'production';
        }
        return 'demo';
    }

    /**
     * Get max demo session duration in seconds.
     *
     * Reads from config (set by API response), falls back to 120 (2 minutes).
     * This value applies to demo mode, test mode domains, and unclaimed instances.
     *
     * @return int Demo session duration in seconds
     */
    public static function get_max_demo_session_duration(): int {
        return (int) get_config('quizaccess_ethiclens', 'max_demo_session_duration') ?: 120;
    }

    /**
     * Get the effective maximum distinct students admitted per session.
     *
     * Reads the value cached by `refresh_status()`/`register_instance()` (the
     * platform's `ETHICLENS_MAX_STUDENT_PARTICIPANTS_PER_RUN`). Falls back to
     * {@see self::DEFAULT_MAX_STUDENT_PARTICIPANTS_PER_RUN} when it has never
     * been fetched, so the teacher guardrail in `rule.php` always has a value.
     *
     * @return int Maximum students per proctoring session.
     */
    public static function get_max_student_participants(): int {
        $value = (int) get_config('quizaccess_ethiclens', 'max_student_participants_per_run');
        return $value > 0 ? $value : self::DEFAULT_MAX_STUDENT_PARTICIPANTS_PER_RUN;
    }

    /**
     * POST /sessions/start/ with the mobile i18n hash-first transport.
     *
     * Sends the hash, retrying once with the full payload on I18N_HASH_MISS.
     *
     * @param array $data Request body (must already carry mobile_i18n_hash).
     * @param string $token Integration token.
     * @param array $mobilei18n Mobile i18n metadata (hash + payload).
     * @return array Raw request response.
     */
    private static function post_start_session(array $data, string $token, array $mobilei18n): array {
        $response = self::request('POST', '/api/v1/sessions/start/', $data, $token);
        if (
            !$response['success']
            && (($response['http_code'] ?? 0) === 409)
            && (($response['error'] ?? '') === 'I18N_HASH_MISS')
        ) {
            $data['mobile_i18n'] = $mobilei18n['payload'];
            $response = self::request('POST', '/api/v1/sessions/start/', $data, $token);
        }
        return $response;
    }

    /**
     * Start a proctoring session for a student.
     *
     * Called from the AMD module (proctoring.js) during preflight to get
     * a LiveKit token before the Moodle attempt is created.
     *
     * Idempotency is based on (instance, quiz_id, user_id). If the same
     * student requests a session for the same quiz, the existing record
     * is reused without consuming another license.
     *
     * API v2: POST /api/v1/sessions/start/
     * Auth: X-IntegrationLMS-Token header
     *
     * @param int $userid Moodle user ID
     * @param int $quizid Moodle quiz ID
     * @param int $courseid Moodle course ID
     * @param bool $ispractice Whether this is a practice quiz
     * @param int $sessionendat Resolved effective timeclose (0 = no close).
     * @param int $graceseconds Overdue grace period in seconds (0 = none).
     * @return array{success: bool, data?: array, error?: string}
     */
    public static function start_session(
        int $userid,
        int $quizid,
        int $courseid,
        bool $ispractice = false,
        int $sessionendat = 0,
        int $graceseconds = 0
    ): array {
        global $CFG;

        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot start proctoring session.',
            ];
        }

        $data = [
            'site_identifier' => $CFG->siteidentifier,
            'wwwroot' => $CFG->wwwroot,
            'run_key' => execution_manager::get_or_create_active($quizid)->run_key,
            'user_id' => $userid,
            'quiz_id' => $quizid,
            'course_id' => $courseid,
            'is_practice_mode' => $ispractice,
            'session_end_at' => $sessionendat,
            'grace_seconds' => $graceseconds,
        ];

        $mobilei18n = self::get_i18n_metadata('mobile');
        $data['mobile_i18n_hash'] = $mobilei18n['hash'];
        $response = self::post_start_session($data, $token, $mobilei18n);

        // Auto-heal (ADR-0016 §2 / ADR-0023 §7): the server closed this run
        // (automatic closer or dashboard). The run_key is burned by the unique
        // constraint, so rotate to a fresh local execution and retry once in
        // the same request; the Start button must never dead-end.
        if (
            !$response['success']
            && (($response['http_code'] ?? 0) === 409)
            && (($response['error'] ?? '') === 'RUN_CLOSED')
        ) {
            $rotated = execution_manager::rotate_run_key($quizid);
            $data['run_key'] = $rotated->run_key;
            $response = self::post_start_session($data, $token, $mobilei18n);
            // Reuse the run_id already in the response; no extra batch call.
            if (!empty($response['success']) && !empty($response['data']['run_id'])) {
                execution_manager::set_active_session_id($quizid, (string) $response['data']['run_id']);
            }
        }

        if ($response['success'] && !empty($response['data'])) {
            return [
                'success' => true,
                'data' => $response['data'],
            ];
        }

        // Map HTTP error codes to user-friendly messages.
        $httpcode = (int) ($response['http_code'] ?? 0);
        $error = $response['error'] ?? 'Unknown error';
        // Preserve the raw backend business code so the caller can branch on
        // transient conditions (e.g. REVOCATION_PENDING -> retry) instead of
        // showing a hard error (ADR-0019).
        $errorcode = (string) ($response['error'] ?? '');

        if ($httpcode === 402) {
            $error = get_string('session_error_quota', 'quizaccess_ethiclens');
        } else if ($httpcode === 403) {
            // Could be domain disabled or site_identifier mismatch.
            $error = $response['data']['message'] ?? $response['error'] ?? $error;
        } else if ($httpcode === 409) {
            // Business conflicts: map the backend code to a friendly string.
            $errorkeys = [
                'ROOM_FULL' => 'session_error_room_full',
                'RUN_CLOSED' => 'session_error_run_closed',
                'RUN_CLOSING' => 'session_error_run_closing',
                'REVOCATION_PENDING' => 'session_error_setup_pending',
            ];
            $error = isset($errorkeys[$error])
                ? get_string($errorkeys[$error], 'quizaccess_ethiclens')
                : get_string('session_error_start', 'quizaccess_ethiclens', $error);
        }

        return [
            'success' => false,
            'error' => $error,
            'error_code' => $errorcode,
            'http_code' => $httpcode,
        ];
    }

    /**
     * Unlock a reserved license block (ADR-0016 two-phase flow).
     *
     * Called server-to-server from ajax_proctoring_ready.php right before
     * opening Tab 2. Retrying is idempotent; a 409 NO_ACTIVE_RESERVATION means
     * the integration must restart with a new start.
     *
     * API v2: POST /api/v1/sessions/unlock/
     * Auth: X-IntegrationLMS-Token header
     *
     * @param string $runkey Opaque run key of the active execution
     * @param int $participantid Moodle user ID of the student
     * @param string|null $blockid Reserved block id (billable modes)
     * @param string $mode Non-billable mode (demo/practice/test) or ''
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function unlock_session(
        string $runkey,
        int $participantid,
        ?string $blockid = null,
        string $mode = ''
    ): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot unlock session.',
            ];
        }

        $data = [
            'run_key' => $runkey,
            'participant_id' => $participantid,
        ];
        if (!empty($blockid)) {
            $data['block_id'] = $blockid;
        }
        if (!empty($mode)) {
            $data['mode'] = $mode;
        }

        $response = self::request('POST', '/api/v1/sessions/unlock/', $data, $token);

        if ($response['success']) {
            return [
                'success' => true,
                'data' => $response['data'] ?? [],
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Unlock failed.',
            'http_code' => $response['http_code'] ?? 0,
        ];
    }

    /**
     * Unlock with a bounded retry/backoff.
     *
     * A `409 NO_ACTIVE_RESERVATION` is not retried: the integration must
     * restart with a new `start`. Non-retryable client errors (400/401/403)
     * are returned as-is.
     *
     * @param string $runkey
     * @param int $participantid
     * @param string|null $blockid
     * @param string $mode
     * @param int $attempts
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function unlock_session_with_retry(
        string $runkey,
        int $participantid,
        ?string $blockid = null,
        string $mode = '',
        int $attempts = 3
    ): array {
        $delays = [500000, 1000000, 2000000];
        $last = [
            'success' => false,
            'error' => 'Unlock failed.',
            'http_code' => 0,
        ];
        for ($i = 0; $i < $attempts; $i++) {
            $result = self::unlock_session($runkey, $participantid, $blockid, $mode);
            if ($result['success']) {
                return $result;
            }
            $code = $result['http_code'] ?? 0;
            $error = $result['error'] ?? '';
            if ($code === 409 && $error === 'NO_ACTIVE_RESERVATION') {
                return $result;
            }
            if (in_array($code, [400, 401, 403], true)) {
                return $result;
            }
            $last = $result;
            if ($i < $attempts - 1) {
                usleep($delays[$i] ?? 2000000);
            }
        }
        return $last;
    }

    /**
     * Close a run server-to-server (plugin-only, ADR-0016 section 7).
     *
     * API v2: POST /api/v1/sessions/close/
     * Auth: X-IntegrationLMS-Token header
     *
     * @param string $runkey Opaque run key of the execution to close
     * @param string $actoridentity Identity of the closing teacher
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function close_session(string $runkey, string $actoridentity = ''): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot close session.',
            ];
        }

        $data = ['run_key' => $runkey];
        if ($actoridentity !== '') {
            $data['actor_identity'] = $actoridentity;
        }

        $response = self::request('POST', '/api/v1/sessions/close/', $data, $token);

        if ($response['success']) {
            return [
                'success' => true,
                'data' => $response['data'] ?? [],
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Close failed.',
            'http_code' => $response['http_code'] ?? 0,
        ];
    }

    /**
     * Batch-resolve backend run status for the reconciliation (ADR-0023 §7).
     *
     * API v2: POST /api/v1/sessions/runs-status/
     * Auth: X-IntegrationLMS-Token header
     *
     * Sends up to RUNS_STATUS_MAX_KEYS keys per request (chunked). On a partial
     * failure the chunks that succeeded are kept and the failed chunk's keys
     * are returned as unresolved (in `missing`); only when every chunk fails
     * does it return success=false so the caller leaves local state unchanged.
     *
     * @param string[] $runkeys Run keys to resolve.
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function get_runs_status(array $runkeys): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot resolve run status.',
            ];
        }

        $keys = [];
        foreach ($runkeys as $runkey) {
            $runkey = (string) $runkey;
            if ($runkey !== '' && !in_array($runkey, $keys, true)) {
                $keys[] = $runkey;
            }
        }
        if (empty($keys)) {
            return [
                'success' => true,
                'data' => ['runs' => [], 'missing' => [], 'server_time' => ''],
            ];
        }

        $runs = [];
        $missing = [];
        $servertime = '';
        $resolvedchunk = false;
        $lasterror = 'Runs status failed.';
        foreach (array_chunk($keys, self::RUNS_STATUS_MAX_KEYS) as $chunk) {
            $response = self::request('POST', '/api/v1/sessions/runs-status/', [
                'run_keys' => $chunk,
            ], $token);
            if (empty($response['success'])) {
                // Partial failure: leave this chunk's keys unresolved (the
                // caller treats them as missing and does not touch those rows)
                // while still applying the chunks that succeeded.
                $lasterror = $response['error'] ?? $lasterror;
                foreach ($chunk as $failedkey) {
                    $missing[] = $failedkey;
                }
                continue;
            }
            $resolvedchunk = true;
            $data = $response['data'] ?? [];
            foreach (($data['runs'] ?? []) as $runkey => $info) {
                $runs[$runkey] = $info;
            }
            foreach (($data['missing'] ?? []) as $missingkey) {
                $missing[] = $missingkey;
            }
            if (!empty($data['server_time'])) {
                $servertime = $data['server_time'];
            }
        }

        if (!$resolvedchunk) {
            // Every chunk failed: no usable data, let the caller skip the sync.
            return ['success' => false, 'error' => $lasterror, 'http_code' => 0];
        }

        return [
            'success' => true,
            'data' => ['runs' => $runs, 'missing' => $missing, 'server_time' => $servertime],
        ];
    }

    /**
     * Pre-attempt gate state for a run (ADR-0026).
     *
     * Called right before Moodle creates the attempt: the run may have been
     * closed since start (proctor, auto-close or Moodle), and a closed run's
     * LiveKit room must not be started into. Returns:
     *   - 'open'    active or closing (closing is transient; let the flow try);
     *   - 'closed'  closed, or unknown to the backend (stale/rotated run_key);
     *   - 'unknown' the status could not be resolved after a short retry.
     *
     * A transient backend failure is retried; the caller fails closed on
     * 'unknown' (better a retry than starting a possibly-closed run).
     *
     * @param string $runkey
     * @param int $attempts
     * @return string 'open'|'closed'|'unknown'
     */
    public static function run_gate_state(string $runkey, int $attempts = 2): string {
        $delays = [200000, 500000];
        for ($i = 0; $i < $attempts; $i++) {
            $result = self::get_runs_status([$runkey]);
            if (!empty($result['success'])) {
                $data = $result['data'] ?? [];
                $info = $data['runs'][$runkey] ?? null;
                if (!is_array($info)) {
                    // Unknown to the backend: the run_key is stale or rotated.
                    return 'closed';
                }
                $status = (string) ($info['status'] ?? '');
                return $status === 'closed' ? 'closed' : 'open';
            }
            if ($i < $attempts - 1) {
                usleep($delays[$i] ?? 500000);
            }
        }
        return 'unknown';
    }

    /**
     * Delete a closed session's data early on teacher request (ADR-0024 §5).
     *
     * API v2: POST /api/v1/sessions/purge/
     * Auth: X-IntegrationLMS-Token header
     *
     * Removes the session's S3 evidence and canonical rows (chat, alerts,
     * diagnostics, profile photos). Only closed runs can be purged; the
     * backend keeps the run and billing rows. Idempotent.
     *
     * @param string $runkey Opaque run key of the closed execution.
     * @param int $quizid Moodle quiz ID (cross-checked server-side).
     * @param string $actoridentity Identity of the requesting teacher.
     * @param string $reason Short audit reason.
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function purge_session(
        string $runkey,
        int $quizid,
        string $actoridentity = '',
        string $reason = ''
    ): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot purge session.',
            ];
        }

        $data = ['run_key' => $runkey, 'quiz_id' => $quizid];
        if ($actoridentity !== '') {
            $data['actor_identity'] = $actoridentity;
        }
        if ($reason !== '') {
            $data['reason'] = $reason;
        }

        $response = self::request('POST', '/api/v1/sessions/purge/', $data, $token);

        if ($response['success']) {
            return [
                'success' => true,
                'data' => $response['data'] ?? [],
            ];
        }

        $errorcode = (string) ($response['error'] ?? '');
        if ($errorcode === 'RUN_NOT_CLOSED') {
            $error = get_string('sessions_purge_error_not_closed', 'quizaccess_ethiclens');
        } else if ($errorcode === 'RUN_NOT_FOUND') {
            $error = get_string('sessions_purge_error_not_found', 'quizaccess_ethiclens');
        } else {
            $error = $response['error'] ?? 'Purge failed.';
        }

        return [
            'success' => false,
            'error' => $error,
            'error_code' => $errorcode,
            'http_code' => $response['http_code'] ?? 0,
        ];
    }

    /**
     * Release a reserved preflight block on student cancel (plugin-only).
     *
     * API v2: POST /api/v1/sessions/release-preflight/
     * Auth: X-IntegrationLMS-Token header
     *
     * Aborts the un-started reservation (refund), revokes its preflight token
     * issuances and removes both student identities. Best-effort from the
     * browser: a failure falls back to the preflight lease + reconciler.
     *
     * @param string $runkey Opaque run key of the active execution
     * @param int $participantid External participant id (Moodle user id)
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function release_preflight(string $runkey, int $participantid): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot release session.',
            ];
        }

        $response = self::request('POST', '/api/v1/sessions/release-preflight/', [
            'run_key' => $runkey,
            'participant_id' => $participantid,
        ], $token);

        if ($response['success']) {
            return [
                'success' => true,
                'data' => $response['data'] ?? [],
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Release failed.',
            'http_code' => $response['http_code'] ?? 0,
        ];
    }

    /**
     * End a student supervision session when the quiz attempt is submitted.
     *
     * API v2: POST /api/v1/sessions/student-finish/
     * Auth: X-IntegrationLMS-Token header
     *
     * Marks the continuous session finished (the next preflight allocates a
     * fresh billable block), revokes the participant's issuances and removes
     * both student identities (laptop + mobile) so the mobile stops publishing
     * once the exam is over. Idempotent.
     *
     * Called synchronously from the `attempt_submitted` observer, so it uses a
     * bounded `FINISH_TIMEOUT` instead of the general 30s: the backend finishes
     * server-side even if this client gives up waiting, so the shorter timeout
     * only limits how long the student's submit can be held open.
     *
     * @param string $runkey Opaque run key of the active execution
     * @param int $participantid External participant id (Moodle user id)
     * @param int|null $attemptid Moodle quiz attempt id (per-attempt alert key)
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function finish_student_session(
        string $runkey,
        int $participantid,
        ?int $attemptid = null
    ): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot finish session.',
            ];
        }

        $payload = [
            'run_key' => $runkey,
            'participant_id' => $participantid,
        ];
        if ($attemptid !== null) {
            $payload['attempt_id'] = $attemptid;
        }

        $response = self::request(
            'POST',
            '/api/v1/sessions/student-finish/',
            $payload,
            $token,
            'X-IntegrationLMS-Token',
            self::FINISH_TIMEOUT
        );

        if ($response['success']) {
            return [
                'success' => true,
                'data' => $response['data'] ?? [],
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Finish failed.',
            'http_code' => $response['http_code'] ?? 0,
        ];
    }

    /**
     * Get a read-only review token for a closed run (ADR-0016 section 6).
     *
     * API v2: POST /api/v1/sessions/review-token/
     * Auth: X-IntegrationLMS-Token header
     *
     * The request is scoped by run_key; quiz_id is not sent because a restored
     * run_key may legitimately repeat across quizzes (see the restore
     * subplugin semantics).
     *
     * @param string $runkey Opaque run key of the closed execution
     * @param int $teacherid Moodle user ID of the reviewer
     * @param string $teachername Display name
     * @param array $studentnames Dictionary mapping 'student-{id}' to real names
     * @param string $timezone IANA timezone of the teacher
     * @param string $quizurl Absolute URL of the quiz view page
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function get_review_token(
        string $runkey,
        int $teacherid,
        string $teachername = '',
        array $studentnames = [],
        string $timezone = '',
        string $quizurl = ''
    ): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot generate review token.',
            ];
        }

        $data = [
            'run_key' => $runkey,
            'teacher_id' => $teacherid,
        ];
        if ($teachername !== '') {
            $data['teacher_name'] = $teachername;
        }
        if (!empty($studentnames)) {
            $data['student_names'] = $studentnames;
        }
        if ($timezone !== '') {
            $data['timezone'] = $timezone;
        }
        if ($quizurl !== '') {
            $data['quiz_url'] = $quizurl;
        }

        $proctori18n = self::get_i18n_metadata('proctor');
        $data['proctor_i18n_hash'] = $proctori18n['hash'];

        $response = self::post_with_proctor_i18n(
            '/api/v1/sessions/review-token/',
            $data,
            $token,
            $proctori18n,
            false
        );

        if ($response['success']) {
            return [
                'success' => true,
                'data' => $response['data'] ?? [],
            ];
        }

        $error = $response['error'] ?? 'Review token failed.';
        if ($error === 'RUN_PURGED') {
            $error = get_string('sessions_review_error_purged', 'quizaccess_ethiclens');
        }
        return [
            'success' => false,
            'error' => $error,
            'http_code' => $response['http_code'] ?? 0,
        ];
    }

    /**
     * Generic i18n catalog ingestion for a given namespace.
     *
     * Uses hash-first flow:
     * - Phase 1: send `{prefix}_i18n_hash`
     * - Phase 2: on 409 hash miss, retry with full `{prefix}_i18n` payload.
     *
     * @param string $prefix Namespace prefix: 'sdk', 'mobile', 'proctor', or 'plugin'.
     * @param string $endpoint API endpoint path.
     * @param string $misscode Expected error code on hash miss.
     * @param bool $noretry If true, skip 409 retry fallback (best-effort mode).
     * @return array{success: bool, error?: string}
     */
    private static function ingest_i18n(
        string $prefix,
        string $endpoint,
        string $misscode,
        bool $noretry = false
    ): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot ingest ' . $prefix . ' i18n.',
            ];
        }

        $hashkey = $prefix . '_i18n_hash';
        $payloadkey = $prefix . '_i18n';
        $metadata = self::get_i18n_metadata($prefix);
        $data = [
            $hashkey => $metadata['hash'],
        ];

        $response = self::request('POST', $endpoint, $data, $token);

        if (
            !$noretry
            &&
            !$response['success']
            && (($response['http_code'] ?? 0) === 409)
            && (($response['error'] ?? '') === $misscode)
        ) {
            $data[$payloadkey] = $metadata['payload'];
            $response = self::request('POST', $endpoint, $data, $token);
        }

        if ($response['success']) {
            return ['success' => true];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? ucfirst($prefix) . ' i18n ingest failed.',
        ];
    }

    /**
     * Ingest SDK i18n catalog in backend for durable contribution tracking.
     *
     * @param bool $noretry If true, skip 409 retry fallback (best-effort mode).
     * @return array{success: bool, error?: string}
     */
    public static function ingest_sdk_i18n(bool $noretry = false): array {
        return self::ingest_i18n('sdk', '/api/v1/sessions/sdk-i18n/', 'SDK_I18N_HASH_MISS', $noretry);
    }

    /**
     * Ingest mobile i18n catalog in backend for durable contribution tracking.
     *
     * @param bool $noretry If true, skip 409 retry fallback (best-effort mode).
     * @return array{success: bool, error?: string}
     */
    public static function ingest_mobile_i18n(bool $noretry = false): array {
        return self::ingest_i18n('mobile', '/api/v1/sessions/mobile-i18n/', 'I18N_HASH_MISS', $noretry);
    }

    /**
     * Ingest proctor i18n catalog in backend for durable contribution tracking.
     *
     * @param bool $noretry If true, skip 409 retry fallback (best-effort mode).
     * @return array{success: bool, error?: string}
     */
    public static function ingest_proctor_i18n(bool $noretry = false): array {
        return self::ingest_i18n('proctor', '/api/v1/sessions/proctor-i18n-ingest/', 'PROCTOR_I18N_HASH_MISS', $noretry);
    }

    /**
     * Ingest plugin i18n catalog in backend for durable contribution tracking.
     *
     * @param bool $noretry If true, skip 409 retry fallback (best-effort mode).
     * @return array{success: bool, error?: string}
     */
    public static function ingest_plugin_i18n(bool $noretry = false): array {
        return self::ingest_i18n('plugin', '/api/v1/sessions/plugin-i18n/', 'PLUGIN_I18N_HASH_MISS', $noretry);
    }

    /**
     * POST /sessions/proctor-token/ with the proctor i18n hash-first transport.
     *
     * @param array $data Request body (must already carry proctor_i18n_hash).
     * @param string $token Integration token.
     * @param array $proctori18n Proctor i18n metadata (hash + payload).
     * @param bool $noretry If true, skip the 409 hash-miss payload retry.
     * @return array Raw request response.
     */
    private static function post_proctor_token(
        array $data,
        string $token,
        array $proctori18n,
        bool $noretry
    ): array {
        return self::post_with_proctor_i18n(
            '/api/v1/sessions/proctor-token/',
            $data,
            $token,
            $proctori18n,
            $noretry
        );
    }

    /**
     * POST an endpoint that uses the proctor i18n hash-first transport.
     *
     * @param string $endpoint API path.
     * @param array $data Request body (must already carry proctor_i18n_hash).
     * @param string $token Integration token.
     * @param array $proctori18n Proctor i18n metadata (hash + payload).
     * @param bool $noretry If true, skip the 409 hash-miss payload retry.
     * @return array Raw request response.
     */
    private static function post_with_proctor_i18n(
        string $endpoint,
        array $data,
        string $token,
        array $proctori18n,
        bool $noretry
    ): array {
        $response = self::request('POST', $endpoint, $data, $token);
        if (
            !$noretry
            && !$response['success']
            && (($response['http_code'] ?? 0) === 409)
            && (($response['error'] ?? '') === 'PROCTOR_I18N_HASH_MISS')
        ) {
            $data['proctor_i18n'] = $proctori18n['payload'];
            $response = self::request('POST', $endpoint, $data, $token);
        }
        return $response;
    }

    /**
     * Get a LiveKit teacher token for the proctor dashboard.
     *
     * Called when a teacher clicks "Monitor Exam" to open the proctor
     * dashboard in the current tab (Ctrl+click for a new one).
     *
     * API v2: POST /api/v1/sessions/proctor-token/
     * Auth: X-IntegrationLMS-Token header
     *
     * @param int $quizid Moodle quiz ID
     * @param string $runkey Opaque run key of the active execution (ADR-0016).
     * @param int $teacherid Moodle user ID of the teacher
     * @param string $teachername Display name for the teacher
     * @param array $studentnames Dictionary mapping 'student-{id}' to real names
     * @param int $sessionendat Resolved run-wide effective timeclose (0 = no close).
     * @param int $graceseconds Overdue grace period in seconds (0 = none).
     * @param bool $noretry If true, skip 409 retry fallback.
     * @param string $timezone IANA timezone of the teacher (for dashboard display).
     * @param string $quizurl Absolute URL of the quiz view page, carried into the
     *                       dashboard bootstrap so a terminal screen can link the
     *                       teacher back to reopen supervision (ADR-0023 §6).
     * @param int $courseid Moodle course id of the quiz (0 = unknown). Lets the
     *                      backend resolve/backfill the run's course_ref.
     * @return array{success: bool, data?: array, error?: string}
     */
    public static function get_proctor_token(
        int $quizid,
        string $runkey,
        int $teacherid,
        string $teachername = '',
        array $studentnames = [],
        int $sessionendat = 0,
        int $graceseconds = 0,
        bool $noretry = false,
        string $timezone = '',
        string $quizurl = '',
        int $courseid = 0
    ): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot generate proctor token.',
            ];
        }

        $data = [
            'quiz_id' => $quizid,
            'run_key' => $runkey,
            'teacher_id' => $teacherid,
            'session_end_at' => $sessionendat,
            'grace_seconds' => $graceseconds,
        ];
        if (!empty($courseid)) {
            $data['course_id'] = $courseid;
        }
        if (!empty($teachername)) {
            $data['teacher_name'] = $teachername;
        }
        if (!empty($studentnames)) {
            $data['student_names'] = $studentnames;
        }
        if (!empty($timezone)) {
            $data['timezone'] = $timezone;
        }
        if (!empty($quizurl)) {
            $data['quiz_url'] = $quizurl;
        }

        $proctori18n = self::get_i18n_metadata('proctor');
        $data['proctor_i18n_hash'] = $proctori18n['hash'];

        $response = self::post_proctor_token($data, $token, $proctori18n, $noretry);

        // Auto-heal (ADR-0023 §7): a stale run_key means the server closed the
        // run; rotate the local execution and retry once so the teacher never
        // lands on a dead dashboard link.
        if (
            !$response['success']
            && (($response['http_code'] ?? 0) === 409)
            && (($response['error'] ?? '') === 'RUN_CLOSED')
        ) {
            $rotated = execution_manager::rotate_run_key($quizid);
            $data['run_key'] = $rotated->run_key;
            $response = self::post_proctor_token($data, $token, $proctori18n, $noretry);
            // Reuse the run_id already in the response; no extra batch call.
            if (!empty($response['success']) && !empty($response['data']['run_id'])) {
                execution_manager::set_active_session_id($quizid, (string) $response['data']['run_id']);
            }
        }

        if ($response['success'] && !empty($response['data'])) {
            return [
                'success' => true,
                'data' => $response['data'],
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Failed to generate proctor token',
        ];
    }

    /**
     * Fetch student-scoped unified feed from platform backend.
     *
     * Server-to-server endpoint to avoid browser CORS dependencies when Tab 1
     * needs to relay replay history to Tab 2.
     *
     * API: POST /api/v1/sessions/feed-student/
     * Auth: X-IntegrationLMS-Token header
     *
     * @param string $runid Canonical supervision session UUID
     * @param string $studentidentity Student base identity (e.g. student-123)
     * @param int $limit Max number of replay items
     * @return array{success: bool, data?: array, error?: string}
     */
    public static function get_student_feed_history(
        string $runid,
        string $studentidentity,
        int $limit = 200,
        int $sincets = 0
    ): array {
        $token = self::get_active_token();
        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'Instance not registered. Cannot fetch student feed history.',
            ];
        }

        $payload = [
            'run_id' => $runid,
            'student_identity' => $studentidentity,
            'limit' => $limit,
        ];
        if ($sincets > 0) {
            $payload['since_ts'] = $sincets;
        }

        $response = self::request('POST', '/api/v1/sessions/feed-student/', $payload, $token);

        if ($response['success'] && !empty($response['data'])) {
            return [
                'success' => true,
                'data' => $response['data'],
            ];
        }

        return [
            'success' => false,
            'error' => $response['error'] ?? 'Failed to fetch student feed history',
        ];
    }

    /**
     * Get the number of monthly free credits offered by the platform.
     *
     * This value is provided by the API and may change over time.
     * It represents how many free exams per month the plan includes.
     *
     * @return int Monthly free credits (0 if not yet received from API)
     */
    public static function get_monthly_free_credits(): int {
        return (int) get_config('quizaccess_ethiclens', 'monthly_free_credits');
    }

    /**
     * Make an HTTP request to the EthicLens API.
     *
     * Supports two authentication schemes:
     * - 'X-IntegrationLMS-Token' (default): the plugin-level instance token used for
     *   most server-to-server calls.
     * - 'Bearer': per-session Authorization header for student-scoped runtime
     *   calls that require participant-bound identity.
     *
     * @param string $method HTTP method (GET, POST, etc.)
     * @param string $endpoint API endpoint (e.g., /api/v1/instances/register/)
     * @param array|null $data Request body data
     * @param string|null $token API token for authenticated requests
     * @param string $authscheme Authentication scheme: 'X-IntegrationLMS-Token' or 'Bearer'
     * @param int $timeout HTTP timeout in seconds (defaults to the general TIMEOUT).
     * @return array{success: bool, data?: array, error?: string, http_code?: int}
     */
    public static function request(
        string $method,
        string $endpoint,
        ?array $data = null,
        ?string $token = null,
        string $authscheme = 'X-IntegrationLMS-Token',
        int $timeout = self::TIMEOUT
    ): array {
        $url = self::get_api_url() . $endpoint;

        $headers = ['Content-Type: application/json'];
        if ($token) {
            if ($authscheme === 'Bearer') {
                $headers[] = 'Authorization: Bearer ' . $token;
            } else {
                $headers[] = 'X-IntegrationLMS-Token: ' . $token;
            }
        }

        $curl = self::$mockcurl ?: new \curl();
        $curl->setopt([
            'CURLOPT_TIMEOUT' => $timeout,
            'CURLOPT_RETURNTRANSFER' => true,
        ]);

        $options = ['CURLOPT_HTTPHEADER' => $headers];

        if ($method === 'POST') {
            $response = $curl->post($url, json_encode($data), $options);
        } else if ($method === 'GET') {
            $response = $curl->get($url, [], $options);
        } else {
            return ['success' => false, 'error' => 'Unsupported HTTP method'];
        }

        $info = $curl->get_info();
        $httpcode = $info['http_code'] ?? 0;

        // Handle connection errors (unreachable server, DNS failure, timeout, etc.).
        if ($curl->get_errno() || $httpcode === 0) {
            $apiurl = self::get_api_url();
            return [
                'success' => false,
                'error' => get_string('error_connection', 'quizaccess_ethiclens', $apiurl),
                'http_code' => 0,
            ];
        }

        // Parse JSON response.
        $decoded = json_decode($response, true);

        if ($httpcode >= 200 && $httpcode < 300) {
            return [
                'success' => true,
                'data' => $decoded ?? [],
                'http_code' => $httpcode,
            ];
        }

        // Extract error message from response.
        $error = 'HTTP error ' . $httpcode;
        if (is_array($decoded)) {
            if (!empty($decoded['error'])) {
                $error = $decoded['error'];
            } else if (!empty($decoded['detail'])) {
                $error = $decoded['detail'];
            } else if (!empty($decoded['message'])) {
                $error = $decoded['message'];
            }
        }

        return [
            'success' => false,
            'error' => $error,
            'http_code' => $httpcode,
        ];
    }
}
