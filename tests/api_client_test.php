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

/**
 * Unit tests for the api_client class.
 *
 * This test suite verifies the core communication logic with the EthicLens API (v2).
 * It covers the dual-token architecture (Demo vs Production), graceful handling of
 * HTTP errors and network timeouts, and recovery mechanisms for orphaned instances
 * (e.g., when an organization is deleted on the backend).
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversDefaultClass \quizaccess_ethiclens\api_client
 */
final class api_client_test extends \advanced_testcase {
    /**
     * Set up before each test.
     */
    protected function setUp(): void {
        parent::setUp();
        // Reset config before each test.
        $this->resetAfterTest(true);
    }

    /**
     * Tear down after each test.
     */
    protected function tearDown(): void {
        // Remove mock after tests to avoid polluting other tests.
        api_client::set_mock_curl(null);
        parent::tearDown();
    }

    /**
     * Helper to create a curl mock with specific behavior.
     *
     * @param array $response_data The array to encode as JSON response
     * @param int $http_code The HTTP code to simulate
     * @param int $errno The curl errno (0 for success)
     * @return \curl
     */
    private function create_curl_mock(array $responsedata, int $httpcode = 200, int $errno = 0): \curl {
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();

        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn($errno);
        $curlmock->method('get_info')->willReturn(['http_code' => $httpcode]);
        $curlmock->method('post')->willReturn(json_encode($responsedata));
        $curlmock->method('get')->willReturn(json_encode($responsedata));

        return $curlmock;
    }

    /**
     * Build i18n MUC key using the same strategy as api_client.
     *
     * @param string $prefix Namespace prefix.
     * @return string
     */
    private function get_i18n_cache_key_for_test(string $prefix): string {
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
     * Tests successful auto-registration during plugin installation.
     *
     * Given a fresh installation without tokens.
     * When register_instance() is called (simulating db/install.php).
     * Then a demo token, monthly free credits, and support ID should be
     * saved securely in Moodle's configuration database.
     *
     * @covers ::register_instance
     */
    public function test_register_instance_success(): void {
        // Setup mock response for successful registration.
        // API returns fields directly in root JSON.
        $mockresponse = [
            'token' => 'reg_testtoken123',
            'token_type' => 'registration',
            'mode' => 'demo',
            'max_demo_session_duration' => 600,
            'max_student_participants_per_run' => 42,
            'support_id' => 'SU-123456',
            'monthly_free_credits' => 50,
        ];

        $curlmock = $this->create_curl_mock($mockresponse, 200);
        api_client::set_mock_curl($curlmock);

        $result = api_client::register_instance();

        // Verify result.
        $this->assertTrue($result['success'], "Registration failed: " . ($result['error'] ?? 'unknown'));
        $this->assertEquals('reg_testtoken123', $result['registration_token']);

        // Verify configuration was saved properly.
        $this->assertEquals('reg_testtoken123', get_config('quizaccess_ethiclens', 'registration_token'));
        $this->assertEquals('registration', get_config('quizaccess_ethiclens', 'token_type'));
        $this->assertEquals('demo', get_config('quizaccess_ethiclens', 'mode'));
        $this->assertEquals(600, get_config('quizaccess_ethiclens', 'max_demo_session_duration'));
        $this->assertEquals(42, get_config('quizaccess_ethiclens', 'max_student_participants_per_run'));
        $this->assertEquals('SU-123456', get_config('quizaccess_ethiclens', 'support_id'));
        $this->assertEquals(50, get_config('quizaccess_ethiclens', 'monthly_free_credits'));
    }

    /**
     * Tests linking the Moodle site to a EthicLens organization.
     *
     * Given an existing demo registration and a valid claim code.
     * When claim_instance() is executed.
     * Then the system replaces the demo state with a full production token,
     * saving the organization name and the available usage quota limits.
     *
     * @covers ::claim_instance
     */
    public function test_claim_instance_success(): void {
        // Need to be registered first to claim.
        set_config('registration_token', 'reg_existing', 'quizaccess_ethiclens');
        $this->assertTrue(api_client::is_registered());
        $this->assertFalse(api_client::is_claimed());

        // Setup mock response for successful claim.
        $mockresponse = [
            'token' => 'pa_testtoken456',
            'token_type' => 'production',
            'mode' => 'production',
            'support_id' => 'SU-987654',
            'organization' => [
                'name' => 'Test University',
            ],
            'quota' => [
                'monthly_limit' => 1000,
                'monthly_remaining' => 950,
            ],
        ];

        $curlmock = $this->create_curl_mock($mockresponse, 200);
        api_client::set_mock_curl($curlmock);

        $result = api_client::claim_instance('VALIDCODE');

        // Verify result.
        $this->assertTrue($result['success'], "Claim failed: " . ($result['error'] ?? 'unknown'));

        // Verify configuration.
        $this->assertEquals('pa_testtoken456', get_config('quizaccess_ethiclens', 'api_token'));
        $this->assertEquals('production', get_config('quizaccess_ethiclens', 'mode'));
        $this->assertEquals('SU-987654', get_config('quizaccess_ethiclens', 'support_id'));
        $this->assertEquals('Test University', get_config('quizaccess_ethiclens', 'organization_name'));
        $this->assertEquals(1000, get_config('quizaccess_ethiclens', 'quota_monthly_limit'));
        $this->assertEquals(950, get_config('quizaccess_ethiclens', 'quota_monthly_remaining'));
        $this->assertTrue(api_client::is_claimed());
    }

    /**
     * Tests the claim security barrier when the plugin hasn't auto-registered.
     *
     * Given a fresh installation that failed to register (no reg_ token).
     * When claim_instance() is called.
     * Then the process fails immediately, instructing the user to register first.
     *
     * @covers ::claim_instance
     */
    public function test_claim_instance_without_registration_fails(): void {
        // Ensure not registered.
        set_config('registration_token', '', 'quizaccess_ethiclens');

        $result = api_client::claim_instance('SOMECODE');

        $this->assertFalse($result['success']);
        $this->assertEquals('Instance not registered. Please register first.', $result['error']);
    }

    /**
     * Tests resilience against total network failures (timeouts/blocked URLs).
     *
     * Given an environment with no internet access or a strict firewall.
     * When any API request is attempted.
     * Then Moodle should not crash with a fatal PHP error. Instead, it catches
     * the cURL error (e.g. timeout) and returns a formatted i18n error string.
     *
     * @covers ::request
     */
    public function test_network_error_handling(): void {
        // Simulate a complete network failure (curl error).
        $curlmock = $this->create_curl_mock([], 0, 28); // 28 is CURLE_OPERATION_TIMEDOUT
        api_client::set_mock_curl($curlmock);

        $result = api_client::request('GET', '/test/endpoint');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('cannot connect', $result['error']);
        $this->assertEquals(0, $result['http_code']);
    }

    /**
     * Tests the dual-token hierarchy resolution.
     *
     * Given both a registration (demo) token and a production token exist.
     * When the system resolves the active token.
     * Then it must prioritize the production token for API calls over the demo one.
     *
     * @covers ::get_active_token
     * @covers ::get_active_token_type
     */
    public function test_active_token_resolution(): void {
        // Case 1: Neither token exists.
        $this->assertNull(api_client::get_active_token());
        $this->assertNull(api_client::get_active_token_type());

        // Case 2: Only registration token exists.
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $this->assertEquals('reg_123', api_client::get_active_token());
        $this->assertEquals('registration', api_client::get_active_token_type());

        // Case 3: Both tokens exist (production should take precedence).
        set_config('api_token', 'pa_456', 'quizaccess_ethiclens');
        $this->assertEquals('pa_456', api_client::get_active_token());
        $this->assertEquals('production', api_client::get_active_token_type());
    }

    /**
     * Tests portal URL default and override behavior.
     *
     * Given no explicit portal_url setting.
     * When get_portal_url() is called.
     * Then it should return the production default.
     *
     * Given a configured portal_url ending with '/'.
     * When get_portal_url() is called.
     * Then it should return the same URL without trailing slash.
     *
     * @covers ::get_portal_url
     */
    public function test_get_portal_url_default_and_override(): void {
        $this->assertEquals(api_client::DEFAULT_PORTAL_URL, api_client::get_portal_url());

        set_config('portal_url', 'https://example.com/portal/', 'quizaccess_ethiclens');
        $this->assertEquals('https://example.com/portal', api_client::get_portal_url());
    }

    /**
     * Tests the fail-safe recovery for orphaned or revoked production tokens.
     *
     * Given an administrator deletes the organization on the EthicLens backend.
     * When Moodle attempts to refresh its status and gets an HTTP 401 Unauthorized.
     * Then the plugin gracefully intercepts the error, deletes the production token,
     * downgrades itself automatically to demo mode, and continues functioning.
     *
     * @covers ::refresh_status
     */
    public function test_refresh_status_handles_orphaned_instance(): void {
        // Setup a claimed instance.
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        set_config('api_token', 'pa_456', 'quizaccess_ethiclens');
        set_config('mode', 'production', 'quizaccess_ethiclens');

        // Simulate 401 response (token revoked/orphaned).
        $mockresponse = [
            'error' => 'Invalid token',
            'detail' => 'Token has been revoked or instance unlinked',
        ];
        $curlmock = $this->create_curl_mock($mockresponse, 401);
        api_client::set_mock_curl($curlmock);

        $result = api_client::refresh_status();

        // Even though it's a 401, the method handles cleanup and returns success=true with a warning.
        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('warning', $result);

        // Verify it reverted to demo mode.
        $this->assertEquals('', get_config('quizaccess_ethiclens', 'api_token'));
        $this->assertEquals('demo', get_config('quizaccess_ethiclens', 'mode'));
        $this->assertEquals('registration', get_config('quizaccess_ethiclens', 'token_type'));
    }

    /**
     * refresh_status persists the effective per-session student cap.
     *
     * @covers ::refresh_status
     */
    public function test_refresh_status_stores_student_capacity(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $mockresponse = [
            'is_verified' => false,
            'mode' => 'demo',
            'token_type' => 'registration',
            'max_demo_session_duration' => 300,
            'max_student_participants_per_run' => 17,
            'monthly_free_credits' => 50,
        ];
        api_client::set_mock_curl($this->create_curl_mock($mockresponse, 200));

        $result = api_client::refresh_status();

        $this->assertTrue($result['success']);
        $this->assertEquals(17, get_config('quizaccess_ethiclens', 'max_student_participants_per_run'));
        $this->assertEquals(17, api_client::get_max_student_participants());
    }

    /**
     * get_max_student_participants falls back to the platform default.
     *
     * @covers ::get_max_student_participants
     */
    public function test_get_max_student_participants_falls_back_to_default(): void {
        unset_config('max_student_participants_per_run', 'quizaccess_ethiclens');
        $this->assertEquals(
            api_client::DEFAULT_MAX_STUDENT_PARTICIPANTS_PER_RUN,
            api_client::get_max_student_participants()
        );

        set_config('max_student_participants_per_run', 0, 'quizaccess_ethiclens');
        $this->assertEquals(
            api_client::DEFAULT_MAX_STUDENT_PARTICIPANTS_PER_RUN,
            api_client::get_max_student_participants()
        );

        set_config('max_student_participants_per_run', 12, 'quizaccess_ethiclens');
        $this->assertEquals(12, api_client::get_max_student_participants());
    }

    /**
     * Ensure ingest_sdk_i18n sends hash first and retries with payload.
     *
     * @covers ::ingest_sdk_i18n
     */
    public function test_ingest_sdk_i18n_retries_with_payload_on_hash_miss(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $capturedurls = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturnOnConsecutiveCalls(
            ['http_code' => 409],
            ['http_code' => 200],
        );
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads, &$capturedurls) {
            $capturedurls[] = $url;
            $capturedpayloads[] = json_decode($data, true);
            if (count($capturedpayloads) === 1) {
                return json_encode(['error' => 'SDK_I18N_HASH_MISS']);
            }

            return json_encode(['ok' => true]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::ingest_sdk_i18n();

        $this->assertTrue($result['success']);
        $this->assertCount(2, $capturedpayloads);
        $this->assertStringEndsWith('/api/v1/sessions/sdk-i18n/', $capturedurls[0]);
        $this->assertArrayHasKey('sdk_i18n_hash', $capturedpayloads[0]);
        $this->assertArrayHasKey('sdk_i18n', $capturedpayloads[1]);
    }

    /**
     * Ensure ingest_mobile_i18n sends hash first and retries with payload.
     *
     * @covers ::ingest_mobile_i18n
     */
    public function test_ingest_mobile_i18n_retries_with_payload_on_hash_miss(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $capturedurls = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturnOnConsecutiveCalls(
            ['http_code' => 409],
            ['http_code' => 200],
        );
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads, &$capturedurls) {
            $capturedurls[] = $url;
            $capturedpayloads[] = json_decode($data, true);
            if (count($capturedpayloads) === 1) {
                return json_encode(['error' => 'I18N_HASH_MISS']);
            }

            return json_encode(['ok' => true]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::ingest_mobile_i18n();

        $this->assertTrue($result['success']);
        $this->assertCount(2, $capturedpayloads);
        $this->assertStringEndsWith('/api/v1/sessions/mobile-i18n/', $capturedurls[0]);
        $this->assertArrayHasKey('mobile_i18n_hash', $capturedpayloads[0]);
        $this->assertArrayHasKey('mobile_i18n', $capturedpayloads[1]);
    }

    /**
     * Ensure ingest_proctor_i18n sends hash first and retries with payload.
     *
     * @covers ::ingest_proctor_i18n
     */
    public function test_ingest_proctor_i18n_retries_with_payload_on_hash_miss(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $capturedurls = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturnOnConsecutiveCalls(
            ['http_code' => 409],
            ['http_code' => 200],
        );
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads, &$capturedurls) {
            $capturedurls[] = $url;
            $capturedpayloads[] = json_decode($data, true);
            if (count($capturedpayloads) === 1) {
                return json_encode(['error' => 'PROCTOR_I18N_HASH_MISS']);
            }

            return json_encode(['ok' => true]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::ingest_proctor_i18n();

        $this->assertTrue($result['success']);
        $this->assertCount(2, $capturedpayloads);
        $this->assertStringEndsWith('/api/v1/sessions/proctor-i18n-ingest/', $capturedurls[0]);
        $this->assertArrayHasKey('proctor_i18n_hash', $capturedpayloads[0]);
        $this->assertArrayHasKey('proctor_i18n', $capturedpayloads[1]);
    }

    /**
     * Ensure ingest_plugin_i18n sends hash first and retries with payload.
     *
     * @covers ::ingest_plugin_i18n
     */
    public function test_ingest_plugin_i18n_retries_with_payload_on_hash_miss(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $capturedurls = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturnOnConsecutiveCalls(
            ['http_code' => 409],
            ['http_code' => 200],
        );
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads, &$capturedurls) {
            $capturedurls[] = $url;
            $capturedpayloads[] = json_decode($data, true);
            if (count($capturedpayloads) === 1) {
                return json_encode(['error' => 'PLUGIN_I18N_HASH_MISS']);
            }

            return json_encode(['ok' => true]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::ingest_plugin_i18n();

        $this->assertTrue($result['success']);
        $this->assertCount(2, $capturedpayloads);
        $this->assertStringEndsWith('/api/v1/sessions/plugin-i18n/', $capturedurls[0]);
        $this->assertArrayHasKey('plugin_i18n_hash', $capturedpayloads[0]);
        $this->assertArrayHasKey('plugin_i18n', $capturedpayloads[1]);
    }

    /**
     * Ensure ingest methods fail fast when no active token exists.
     *
     * @covers ::ingest_sdk_i18n
     * @covers ::ingest_mobile_i18n
     * @covers ::ingest_proctor_i18n
     * @covers ::ingest_plugin_i18n
     */
    public function test_ingest_methods_fail_without_registration_token(): void {
        set_config('registration_token', '', 'quizaccess_ethiclens');
        set_config('api_token', '', 'quizaccess_ethiclens');

        $this->assertFalse(api_client::ingest_sdk_i18n()['success']);
        $this->assertFalse(api_client::ingest_mobile_i18n()['success']);
        $this->assertFalse(api_client::ingest_proctor_i18n()['success']);
        $this->assertFalse(api_client::ingest_plugin_i18n()['success']);
    }

    /**
     * Ensure ingest methods do not retry on non-409 errors.
     *
     * @covers ::ingest_sdk_i18n
     */
    public function test_ingest_sdk_i18n_does_not_retry_on_non_409_error(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 500]);
        $curlmock->expects($this->once())->method('post')->willReturn(json_encode(['error' => 'SERVER_ERROR']));

        api_client::set_mock_curl($curlmock);
        $result = api_client::ingest_sdk_i18n();

        $this->assertFalse($result['success']);
    }

    /**
     * Ensure all ingest methods do not retry on non-409 errors.
     *
     * @covers ::ingest_mobile_i18n
     * @covers ::ingest_proctor_i18n
     * @covers ::ingest_plugin_i18n
     */
    public function test_ingest_methods_do_not_retry_on_non_409_error(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $ingestors = [
            [api_client::class, 'ingest_mobile_i18n'],
            [api_client::class, 'ingest_proctor_i18n'],
            [api_client::class, 'ingest_plugin_i18n'],
        ];

        foreach ($ingestors as $ingestor) {
            $curlmock = $this->getMockBuilder(\curl::class)
                ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
                ->getMock();
            $curlmock->method('setopt')->willReturn(true);
            $curlmock->method('get_errno')->willReturn(0);
            $curlmock->method('get_info')->willReturn(['http_code' => 500]);
            $curlmock->expects($this->once())->method('post')->willReturn(json_encode(['error' => 'SERVER_ERROR']));

            api_client::set_mock_curl($curlmock);
            $result = call_user_func($ingestor);

            $this->assertFalse($result['success']);
        }
    }

    /**
     * Ensure start_session retries with full mobile_i18n payload on hash miss.
     *
     * @covers ::start_session
     */
    public function test_start_session_retries_mobile_i18n_on_hash_miss(): void {
        global $CFG;

        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $CFG->siteidentifier = 'site-abc';
        $CFG->wwwroot = 'https://moodle.example.test';

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturnOnConsecutiveCalls(
            ['http_code' => 409],
            ['http_code' => 200],
        );
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            if (count($capturedpayloads) === 1) {
                return json_encode(['error' => 'I18N_HASH_MISS']);
            }

            return json_encode([
                'livekit_token' => 'lk_student',
                'mobile_token' => 'lk_mobile',
                'mobile_code' => 'ABC12345',
                'ws_url' => 'wss://livekit.test',
                'room_name' => 'room-1',
            ]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::start_session(10, 20, 30, false);

        $this->assertTrue($result['success']);
        $this->assertCount(2, $capturedpayloads);
        $this->assertArrayHasKey('mobile_i18n_hash', $capturedpayloads[0]);
        $this->assertArrayHasKey('mobile_i18n', $capturedpayloads[1]);
    }

    /**
     * Ensure start_session fails fast when no active token exists.
     *
     * @covers ::start_session
     */
    public function test_start_session_fails_without_registered_token(): void {
        set_config('registration_token', '', 'quizaccess_ethiclens');
        set_config('api_token', '', 'quizaccess_ethiclens');

        $result = api_client::start_session(10, 20, 30, false);

        $this->assertFalse($result['success']);
        $this->assertEquals('Instance not registered. Cannot start proctoring session.', $result['error']);
    }

    /**
     * Ensure start_session forwards the practice-mode flag to the backend.
     *
     * @covers ::start_session
     */
    public function test_start_session_sends_practice_mode_flag(): void {
        global $CFG;

        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $CFG->siteidentifier = 'site-abc';
        $CFG->wwwroot = 'https://moodle.example.test';

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            return json_encode([
                'livekit_token' => 'lk_student',
                'ws_url' => 'wss://livekit.test',
                'room_name' => 'room-1',
            ]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::start_session(10, 20, 30, true);

        $this->assertTrue($result['success']);
        $this->assertNotEmpty($capturedpayloads);
        $this->assertTrue($capturedpayloads[0]['is_practice_mode']);
    }

    /**
     * Ensure start_session forwards the resolved per-user quiz Timing (ADR-0018).
     *
     * @covers ::start_session
     */
    public function test_start_session_forwards_session_timing(): void {
        global $CFG;

        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $CFG->siteidentifier = 'site-abc';
        $CFG->wwwroot = 'https://moodle.example.test';

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            return json_encode([
                'livekit_token' => 'lk_student',
                'ws_url' => 'wss://livekit.test',
                'room_name' => 'room-1',
            ]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::start_session(10, 20, 30, false, 1234567890, 600);

        $this->assertTrue($result['success']);
        $this->assertSame(1234567890, $capturedpayloads[0]['session_end_at']);
        $this->assertSame(600, $capturedpayloads[0]['grace_seconds']);
    }

    /**
     * The start whitelist must carry consumption_type so the AMD can tell
     * practice (mode 'demo') apart for the end-of-session message.
     *
     * @coversNothing
     */
    public function test_start_response_fields_include_consumption_type(): void {
        $this->assertContains('consumption_type', api_client::START_RESPONSE_FIELDS);
    }
    /**
     * A 402 (no credit) must reach the caller as the friendly quota error and
     * keep the HTTP code, instead of being masked downstream (finding 5).
     *
     * @covers ::start_session
     */
    public function test_start_session_maps_402_to_quota_error_with_http_code(): void {
        global $CFG;

        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $CFG->siteidentifier = 'site-abc';
        $CFG->wwwroot = 'https://moodle.example.test';

        $curlmock = $this->create_curl_mock(['error' => 'QUOTA_EXCEEDED'], 402);
        api_client::set_mock_curl($curlmock);

        $result = api_client::start_session(10, 20, 30, false);

        $this->assertFalse($result['success']);
        $this->assertEquals(
            get_string('session_error_quota', 'quizaccess_ethiclens'),
            $result['error'],
        );
        $this->assertEquals(402, $result['http_code']);
    }

    /**
     * A 409 ROOM_FULL must map to the friendly room-full string.
     *
     * @covers ::start_session
     */
    public function test_start_session_maps_409_room_full_to_friendly_error(): void {
        global $CFG;

        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $CFG->siteidentifier = 'site-abc';
        $CFG->wwwroot = 'https://moodle.example.test';

        $curlmock = $this->create_curl_mock(['error' => 'ROOM_FULL'], 409);
        api_client::set_mock_curl($curlmock);

        $result = api_client::start_session(10, 20, 30, false);

        $this->assertFalse($result['success']);
        $this->assertEquals(
            get_string('session_error_room_full', 'quizaccess_ethiclens'),
            $result['error'],
        );
        $this->assertEquals(409, $result['http_code']);
    }

    /**
     * An unmapped 409 must fall back to the generic start error (with the raw
     * code interpolated), never leak the raw code as the whole message.
     *
     * @covers ::start_session
     */
    public function test_start_session_maps_unknown_409_to_generic_error(): void {
        global $CFG;

        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $CFG->siteidentifier = 'site-abc';
        $CFG->wwwroot = 'https://moodle.example.test';

        $curlmock = $this->create_curl_mock(['error' => 'SOMETHING_NEW'], 409);
        api_client::set_mock_curl($curlmock);

        $result = api_client::start_session(10, 20, 30, false);

        $this->assertFalse($result['success']);
        $this->assertEquals(
            get_string('session_error_start', 'quizaccess_ethiclens', 'SOMETHING_NEW'),
            $result['error'],
        );
        $this->assertEquals(409, $result['http_code']);
    }

    /**
     * A 409 REVOCATION_PENDING must keep the raw backend code so the AMD can
     * offer a targeted retry instead of a hard error (ADR-0019).
     *
     * @covers ::start_session
     */
    public function test_start_session_exposes_revocation_pending_code(): void {
        global $CFG;

        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $CFG->siteidentifier = 'site-abc';
        $CFG->wwwroot = 'https://moodle.example.test';

        $curlmock = $this->create_curl_mock(['error' => 'REVOCATION_PENDING'], 409);
        api_client::set_mock_curl($curlmock);

        $result = api_client::start_session(10, 20, 30, false);

        $this->assertFalse($result['success']);
        $this->assertEquals(
            get_string('session_error_setup_pending', 'quizaccess_ethiclens'),
            $result['error'],
        );
        $this->assertEquals('REVOCATION_PENDING', $result['error_code']);
        $this->assertEquals(409, $result['http_code']);
    }

    /**
     * Ensure get_proctor_token retries with full proctor_i18n payload on hash miss.
     *
     * @covers ::get_proctor_token
     */
    public function test_get_proctor_token_retries_proctor_i18n_on_hash_miss(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturnOnConsecutiveCalls(
            ['http_code' => 409],
            ['http_code' => 200],
        );
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            if (count($capturedpayloads) === 1) {
                return json_encode(['error' => 'PROCTOR_I18N_HASH_MISS']);
            }

            return json_encode([
                'token' => 'proctor-token',
                'ws_url' => 'wss://livekit.test',
                'room_name' => 'room-1',
                'dashboard_url' => 'https://app.ethiclens.test/proctor/room-1',
            ]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::get_proctor_token(10, 'auto-rk-10', 55, 'Teacher', [], 3600, 900);

        $this->assertTrue($result['success']);
        $this->assertCount(2, $capturedpayloads);
        $this->assertSame('auto-rk-10', $capturedpayloads[0]['run_key']);
        $this->assertSame(3600, $capturedpayloads[0]['session_end_at']);
        $this->assertSame(900, $capturedpayloads[0]['grace_seconds']);
        $this->assertArrayHasKey('proctor_i18n_hash', $capturedpayloads[0]);
        $this->assertArrayHasKey('proctor_i18n', $capturedpayloads[1]);
    }

    /**
     * Ensure get_proctor_token forwards the teacher timezone only when provided.
     *
     * @covers ::get_proctor_token
     */
    public function test_get_proctor_token_forwards_timezone(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            return json_encode([
                'token' => 'proctor-token',
                'ws_url' => 'wss://livekit.test',
                'room_name' => 'room-1',
                'dashboard_url' => 'https://app.ethiclens.test/proctor/room-1',
            ]);
        });

        api_client::set_mock_curl($curlmock);
        api_client::get_proctor_token(10, 'auto-rk-10', 55, 'Teacher', [], 3600, 900, false, 'Europe/Madrid');

        $this->assertSame('auto-rk-10', $capturedpayloads[0]['run_key']);
        $this->assertArrayHasKey('timezone', $capturedpayloads[0]);
        $this->assertSame('Europe/Madrid', $capturedpayloads[0]['timezone']);

        $capturedpayloads = [];
        api_client::get_proctor_token(10, 'auto-rk-10', 55, 'Teacher', [], 3600, 900);

        $this->assertSame('auto-rk-10', $capturedpayloads[0]['run_key']);
        $this->assertArrayNotHasKey('timezone', $capturedpayloads[0]);
    }

    /**
     * Ensure get_proctor_token forwards the quiz URL only when provided.
     *
     * @covers ::get_proctor_token
     */
    public function test_get_proctor_token_forwards_quiz_url(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            return json_encode([
                'token' => 'proctor-token',
                'ws_url' => 'wss://livekit.test',
                'room_name' => 'room-1',
                'dashboard_url' => 'https://app.ethiclens.test/proctor/room-1',
            ]);
        });

        api_client::set_mock_curl($curlmock);
        api_client::get_proctor_token(
            10,
            'auto-rk-10',
            55,
            'Teacher',
            [],
            3600,
            900,
            false,
            '',
            'https://moodle.test/mod/quiz/view.php?id=42'
        );

        $this->assertSame(
            'https://moodle.test/mod/quiz/view.php?id=42',
            $capturedpayloads[0]['quiz_url']
        );

        $capturedpayloads = [];
        api_client::get_proctor_token(10, 'auto-rk-10', 55, 'Teacher', [], 3600, 900);

        $this->assertArrayNotHasKey('quiz_url', $capturedpayloads[0]);
    }

    /**
     * Ensure get_proctor_token forwards the course id only when provided.
     *
     * @covers ::get_proctor_token
     */
    public function test_get_proctor_token_forwards_course_id(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            return json_encode([
                'token' => 'proctor-token',
                'ws_url' => 'wss://livekit.test',
                'room_name' => 'room-1',
                'dashboard_url' => 'https://app.ethiclens.test/proctor/room-1',
            ]);
        });

        api_client::set_mock_curl($curlmock);
        api_client::get_proctor_token(10, 'auto-rk-10', 55, 'Teacher', [], 3600, 900, false, '', '', 5);

        $this->assertSame(5, $capturedpayloads[0]['course_id']);

        $capturedpayloads = [];
        api_client::get_proctor_token(10, 'auto-rk-10', 55, 'Teacher', [], 3600, 900);

        $this->assertArrayNotHasKey('course_id', $capturedpayloads[0]);
    }

    /**
     * Ensure unlock_session sends the run_key contract field (ADR-0016).
     *
     * @covers ::unlock_session
     */
    public function test_unlock_session_sends_run_key(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            return json_encode(['data' => ['run_id' => 'uuid-1']]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::unlock_session('auto-rk-10', 5, '3fa85f64-5717-4562-b3fc-2c963f66afa6');

        $this->assertTrue($result['success']);
        $this->assertSame('auto-rk-10', $capturedpayloads[0]['run_key']);
        $this->assertSame(5, $capturedpayloads[0]['participant_id']);
        $this->assertSame('3fa85f64-5717-4562-b3fc-2c963f66afa6', $capturedpayloads[0]['block_id']);
    }

    /**
     * Ensure close_session sends the run_key contract field (ADR-0016).
     *
     * @covers ::close_session
     */
    public function test_close_session_sends_run_key(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            return json_encode(['data' => ['status' => 'closed']]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::close_session('auto-rk-10', 'proctor-3');

        $this->assertTrue($result['success']);
        $this->assertSame('auto-rk-10', $capturedpayloads[0]['run_key']);
        $this->assertSame('proctor-3', $capturedpayloads[0]['actor_identity']);
    }

    /**
     * Ensure get_review_token sends the run_key contract field (ADR-0016).
     *
     * @covers ::get_review_token
     */
    public function test_get_review_token_sends_run_key(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            return json_encode(['data' => ['dashboard_url' => 'https://app.test/proctor/room-1']]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::get_review_token(
            'auto-rk-10',
            55,
            'Teacher',
            [],
            'Europe/Madrid',
            'https://moodle.test/mod/quiz/view.php?id=7'
        );

        $this->assertTrue($result['success']);
        $this->assertSame('auto-rk-10', $capturedpayloads[0]['run_key']);
        $this->assertSame(55, $capturedpayloads[0]['teacher_id']);
        $this->assertSame('Teacher', $capturedpayloads[0]['teacher_name']);
        $this->assertSame('Europe/Madrid', $capturedpayloads[0]['timezone']);
        $this->assertSame(
            'https://moodle.test/mod/quiz/view.php?id=7',
            $capturedpayloads[0]['quiz_url']
        );
        $this->assertArrayHasKey('proctor_i18n_hash', $capturedpayloads[0]);
    }

    /**
     * Ensure get_review_token retries with the proctor i18n payload on hash miss.
     *
     * @covers ::get_review_token
     */
    public function test_get_review_token_retries_with_i18n_payload_on_hash_miss(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturnOnConsecutiveCalls(
            ['http_code' => 409],
            ['http_code' => 200],
        );
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            if (count($capturedpayloads) === 1) {
                return json_encode(['error' => 'PROCTOR_I18N_HASH_MISS']);
            }
            return json_encode(['data' => ['dashboard_url' => 'https://app.test/proctor/room-1']]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::get_review_token('auto-rk-10', 55, 'Teacher');

        $this->assertTrue($result['success']);
        $this->assertCount(2, $capturedpayloads);
        $this->assertArrayHasKey('proctor_i18n_hash', $capturedpayloads[0]);
        $this->assertArrayNotHasKey('proctor_i18n', $capturedpayloads[0]);
        $this->assertArrayHasKey('proctor_i18n', $capturedpayloads[1]);
    }

    /**
     * A 409 RUN_PURGED maps to the friendly review error (ADR-0024).
     *
     * @covers ::get_review_token
     */
    public function test_get_review_token_maps_run_purged(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $curlmock = $this->create_curl_mock(['error' => 'RUN_PURGED'], 409);
        api_client::set_mock_curl($curlmock);

        $result = api_client::get_review_token('auto-rk-10', 55, 'Teacher');

        $this->assertFalse($result['success']);
        $this->assertSame(
            get_string('sessions_review_error_purged', 'quizaccess_ethiclens'),
            $result['error'],
        );
    }

    /**
     * Ensure SDK i18n metadata is stored in Moodle MUC as hash + payload.
     *
     * @covers ::get_sdk_i18n_payload
     */
    public function test_get_sdk_i18n_payload_stores_metadata_in_muc(): void {
        \cache_helper::purge_by_definition('quizaccess_ethiclens', 'i18n_metadata');
        api_client::reset_i18n_request_cache();

        $payload = api_client::get_sdk_i18n_payload();
        $key = $this->get_i18n_cache_key_for_test('sdk');
        $cache = \cache::make('quizaccess_ethiclens', 'i18n_metadata');
        $cached = $cache->get($key);

        $this->assertIsArray($cached);
        $this->assertArrayHasKey('hash', $cached);
        $this->assertArrayHasKey('payload', $cached);
        $this->assertSame($payload, $cached['payload']);

        $canonical = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $expectedhash = hash('sha256', $canonical ?: '');
        $this->assertSame($expectedhash, $cached['hash']);
    }

    /**
     * Ensure SDK i18n payload can be served from MUC across request resets.
     *
     * @covers ::get_sdk_i18n_payload
     */
    public function test_get_sdk_i18n_payload_reads_from_muc_after_request_reset(): void {
        \cache_helper::purge_by_definition('quizaccess_ethiclens', 'i18n_metadata');
        api_client::reset_i18n_request_cache();

        $key = $this->get_i18n_cache_key_for_test('sdk');
        $sentinelpayload = [
            'locale' => current_language(),
            'strings' => [
                'sdk.cache.test' => 'From MUC',
            ],
        ];
        $canonical = json_encode($sentinelpayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sentinelmetadata = [
            'hash' => hash('sha256', $canonical ?: ''),
            'payload' => $sentinelpayload,
        ];

        $cache = \cache::make('quizaccess_ethiclens', 'i18n_metadata');
        $cache->set($key, $sentinelmetadata);

        api_client::reset_i18n_request_cache();
        $payload = api_client::get_sdk_i18n_payload();

        $this->assertSame($sentinelpayload, $payload);
    }

    /**
     * Tests that get_sdk_i18n_payload rebuilds when MUC value is invalid.
     *
     * @covers ::get_sdk_i18n_payload
     */
    public function test_get_sdk_i18n_payload_rebuilds_when_muc_value_invalid(): void {
        \cache_helper::purge_by_definition('quizaccess_ethiclens', 'i18n_metadata');
        api_client::reset_i18n_request_cache();

        $key = $this->get_i18n_cache_key_for_test('sdk');
        $cache = \cache::make('quizaccess_ethiclens', 'i18n_metadata');
        $cache->set($key, ['invalid' => true]);

        $payload = api_client::get_sdk_i18n_payload();
        $cached = $cache->get($key);

        $this->assertIsArray($payload);
        $this->assertIsArray($cached);
        $this->assertArrayHasKey('hash', $cached);
        $this->assertArrayHasKey('payload', $cached);
    }

    /**
     * Tests that the default auth scheme sends X-IntegrationLMS-Token header.
     *
     * Regression guardrail for the authscheme parameter introduced to
     * unify the HTTP client across instance tokens and student bearer
     * tokens.
     *
     * @covers ::request
     */
    public function test_request_uses_instance_token_header_by_default(): void {
        $capturedoptions = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(
            function ($url, $data, $options) use (&$capturedoptions) {
                $capturedoptions = $options;
                return json_encode(['ok' => true]);
            }
        );
        api_client::set_mock_curl($curlmock);

        $result = api_client::request('POST', '/api/v1/test/', ['foo' => 'bar'], 'inst_token_xyz');

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('CURLOPT_HTTPHEADER', $capturedoptions);
        $headers = $capturedoptions['CURLOPT_HTTPHEADER'];
        $this->assertContains('X-IntegrationLMS-Token: inst_token_xyz', $headers);
        foreach ($headers as $header) {
            $this->assertStringStartsNotWith('Authorization:', $header);
        }
    }

    /**
     * Tests that Bearer auth scheme produces the Authorization header.
     *
     * @covers ::request
     */
    public function test_request_uses_bearer_header_when_scheme_is_bearer(): void {
        $capturedoptions = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(
            function ($url, $data, $options) use (&$capturedoptions) {
                $capturedoptions = $options;
                return json_encode(['ok' => true]);
            }
        );
        api_client::set_mock_curl($curlmock);

        $result = api_client::request(
            'POST',
            '/api/v1/test/',
            ['foo' => 'bar'],
            'bearer_jwt_xyz',
            'Bearer'
        );

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('CURLOPT_HTTPHEADER', $capturedoptions);
        $headers = $capturedoptions['CURLOPT_HTTPHEADER'];
        $this->assertContains('Authorization: Bearer bearer_jwt_xyz', $headers);
        foreach ($headers as $header) {
            $this->assertStringStartsNotWith('X-IntegrationLMS-Token:', $header);
        }
    }

    /**
     * Tests that get_student_feed_history forwards since_ts as a watermark
     * and omits it when zero (full replay fallback).
     *
     * @covers ::get_student_feed_history
     */
    public function test_get_student_feed_history_forwards_watermark(): void {
        set_config('api_token', 'pa_prodtoken', 'quizaccess_ethiclens');

        $capturedpayload = null;
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(
            function ($url, $data, $options) use (&$capturedpayload) {
                $capturedpayload = json_decode($data, true);
                return json_encode(['results' => [], 'count' => 0]);
            }
        );
        api_client::set_mock_curl($curlmock);

        // With watermark.
        api_client::get_student_feed_history('abc123', 'student-42', 200, 1700000000000);
        $this->assertArrayHasKey('since_ts', $capturedpayload);
        $this->assertSame(1700000000000, $capturedpayload['since_ts']);

        // Without watermark: key should not be present (full replay intent).
        api_client::get_student_feed_history('abc123', 'student-42', 200, 0);
        $this->assertArrayNotHasKey('since_ts', $capturedpayload);
    }

    /**
     * Returns the SDK build id from the frontend manifest.
     *
     * @covers ::get_sdk_build_id
     */
    public function test_get_sdk_build_id_returns_version_from_manifest(): void {
        $this->purge_sdk_build_id_cache();

        $curlmock = $this->create_curl_mock(['version' => '2026-09-15T18:00:00.000Z.abc1234'], 200);
        api_client::set_mock_curl($curlmock);

        $this->assertSame('2026-09-15T18:00:00.000Z.abc1234', api_client::get_sdk_build_id());
    }

    /**
     * Returns '' when the manifest lacks a version field.
     *
     * @covers ::get_sdk_build_id
     */
    public function test_get_sdk_build_id_empty_on_missing_version(): void {
        $this->purge_sdk_build_id_cache();

        $curlmock = $this->create_curl_mock(['builtAt' => '2026-09-15'], 200);
        api_client::set_mock_curl($curlmock);

        $this->assertSame('', api_client::get_sdk_build_id());
    }

    /**
     * Returns '' when the manifest is not valid JSON (empty response).
     *
     * @covers ::get_sdk_build_id
     */
    public function test_get_sdk_build_id_empty_on_invalid_json(): void {
        $this->purge_sdk_build_id_cache();

        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('get')->willReturn('not-json');
        api_client::set_mock_curl($curlmock);

        $this->assertSame('', api_client::get_sdk_build_id());
    }

    /**
     * Reuses the cached build id for the short TTL (no re-fetch).
     *
     * @covers ::get_sdk_build_id
     */
    public function test_get_sdk_build_id_uses_cache(): void {
        $this->purge_sdk_build_id_cache();

        $curlmock = $this->create_curl_mock(['version' => 'build-one'], 200);
        api_client::set_mock_curl($curlmock);

        $this->assertSame('build-one', api_client::get_sdk_build_id());

        // Second call within the TTL must reuse the cache, not the curl mock.
        $throwingmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $throwingmock->method('setopt')->willReturn(true);
        $throwingmock->method('get_errno')->willReturn(0);
        $throwingmock->method('get_info')->willReturn(['http_code' => 200]);
        $throwingmock->method('get')->willReturnCallback(function (): never {
            throw new \Exception('should not re-fetch');
        });
        api_client::set_mock_curl($throwingmock);

        $this->assertSame('build-one', api_client::get_sdk_build_id());
    }

    /**
     * A failed manifest fetch is negatively cached for a short TTL: a
     * degraded frontend does not stall every render with a blocking request.
     *
     * @covers ::get_sdk_build_id
     */
    public function test_get_sdk_build_id_caches_negative_result(): void {
        $this->purge_sdk_build_id_cache();

        $callcount = 0;
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 503]);
        $curlmock->method('get')->willReturnCallback(function () use (&$callcount): string {
            $callcount++;
            // Empty body: the frontend is down/overloaded (no version to parse).
            return '';
        });
        api_client::set_mock_curl($curlmock);

        $this->assertSame('', api_client::get_sdk_build_id());
        // Second call within the negative TTL must not hit the frontend again.
        $this->assertSame('', api_client::get_sdk_build_id());
        $this->assertSame(1, $callcount);
    }

    /**
     * The student-finish call runs synchronously inside Moodle's submit
     * observer, so it must use the bounded FINISH_TIMEOUT and never the general
     * 30s default (a slow backend must not hold the submit open).
     *
     * @covers ::finish_student_session
     */
    public function test_finish_student_session_uses_bounded_timeout(): void {
        set_config('api_token', 'pa_prodtoken', 'quizaccess_ethiclens');

        $capturedtimeout = null;
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturnCallback(
            function ($options) use (&$capturedtimeout): bool {
                if (isset($options['CURLOPT_TIMEOUT'])) {
                    $capturedtimeout = $options['CURLOPT_TIMEOUT'];
                }
                return true;
            }
        );
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturn(json_encode(['finished' => true]));
        api_client::set_mock_curl($curlmock);

        $result = api_client::finish_student_session('run-1', 42);

        $this->assertTrue($result['success']);
        $this->assertSame(api_client::FINISH_TIMEOUT, $capturedtimeout);
        $this->assertLessThan(api_client::TIMEOUT, $capturedtimeout);
    }

    /**
     * The Moodle attempt id travels with the finish request so the backend can
     * key one informational alert per attempt.
     *
     * @covers ::finish_student_session
     */
    public function test_finish_student_session_sends_attempt_id(): void {
        set_config('api_token', 'pa_prodtoken', 'quizaccess_ethiclens');

        $capturedbody = null;
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(
            function ($url, $data) use (&$capturedbody): string {
                $capturedbody = json_decode($data, true);
                return json_encode(['finished' => true]);
            }
        );
        api_client::set_mock_curl($curlmock);

        $result = api_client::finish_student_session('run-1', 42, 99);

        $this->assertTrue($result['success']);
        $this->assertSame(99, $capturedbody['attempt_id']);
    }

    /**
     * The bounded timeout is scoped to student-finish: unrelated server-to-server
     * calls keep the general 30s timeout.
     *
     * @covers ::close_session
     */
    public function test_close_session_keeps_default_timeout(): void {
        set_config('api_token', 'pa_prodtoken', 'quizaccess_ethiclens');

        $capturedtimeout = null;
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturnCallback(
            function ($options) use (&$capturedtimeout): bool {
                if (isset($options['CURLOPT_TIMEOUT'])) {
                    $capturedtimeout = $options['CURLOPT_TIMEOUT'];
                }
                return true;
            }
        );
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturn(json_encode(['status' => 'closed']));
        api_client::set_mock_curl($curlmock);

        $result = api_client::close_session('run-1');

        $this->assertTrue($result['success']);
        $this->assertSame(api_client::TIMEOUT, $capturedtimeout);
    }

    /**
     * A server-closed run must auto-heal: rotate the local run_key and retry
     * start_session once in the same request (ADR-0016 §2 / ADR-0023 §7).
     *
     * @covers ::start_session
     */
    public function test_start_session_rotates_run_key_on_run_closed(): void {
        global $CFG;

        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $CFG->siteidentifier = 'site-abc';
        $CFG->wwwroot = 'https://moodle.example.test';

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturnOnConsecutiveCalls(
            ['http_code' => 409],
            ['http_code' => 200],
        );
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            if (count($capturedpayloads) === 1) {
                return json_encode(['error' => 'RUN_CLOSED']);
            }
            return json_encode(['livekit_token' => 'lk_student', 'room_name' => 'room-rot']);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::start_session(10, $quiz->id, $course->id, false);

        $this->assertTrue($result['success']);
        $this->assertCount(2, $capturedpayloads);
        $this->assertNotEquals($capturedpayloads[0]['run_key'], $capturedpayloads[1]['run_key']);

        $newactive = execution_manager::get_active($quiz->id);
        $this->assertSame($capturedpayloads[1]['run_key'], $newactive->run_key);
        $oldrow = execution_manager::get_by_run_key($quiz->id, $capturedpayloads[0]['run_key']);
        $this->assertSame(execution_manager::STATUS_CLOSED, $oldrow->status);
    }

    /**
     * Rotation must only trigger on RUN_CLOSED: other 409s surface unchanged.
     *
     * @covers ::start_session
     */
    public function test_start_session_does_not_rotate_on_other_409(): void {
        global $CFG;

        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $CFG->siteidentifier = 'site-abc';
        $CFG->wwwroot = 'https://moodle.example.test';

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 409]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            return json_encode(['error' => 'ROOM_FULL']);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::start_session(10, $quiz->id, $course->id, false);

        $this->assertFalse($result['success']);
        $this->assertSame('ROOM_FULL', $result['error_code']);
        $this->assertCount(1, $capturedpayloads);
        $this->assertSame($capturedpayloads[0]['run_key'], execution_manager::get_active($quiz->id)->run_key);
    }

    /**
     * The teacher monitor path must also rotate on a server-closed run_key.
     *
     * @covers ::get_proctor_token
     */
    public function test_get_proctor_token_rotates_run_key_on_run_closed(): void {
        global $CFG;

        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        $CFG->siteidentifier = 'site-abc';
        $CFG->wwwroot = 'https://moodle.example.test';

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $active = execution_manager::get_or_create_active($quiz->id);

        $capturedpayloads = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturnOnConsecutiveCalls(
            ['http_code' => 409],
            ['http_code' => 200],
        );
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$capturedpayloads) {
            $capturedpayloads[] = json_decode($data, true);
            if (count($capturedpayloads) === 1) {
                return json_encode(['error' => 'RUN_CLOSED']);
            }
            return json_encode(['dashboard_url' => 'https://front.test/proctor/room-rot']);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::get_proctor_token($quiz->id, $active->run_key, 55, 'Teacher');

        $this->assertTrue($result['success']);
        $this->assertSame('https://front.test/proctor/room-rot', $result['data']['dashboard_url']);
        $this->assertCount(2, $capturedpayloads);
        $this->assertNotEquals($capturedpayloads[0]['run_key'], $capturedpayloads[1]['run_key']);
        $this->assertSame(
            $capturedpayloads[1]['run_key'],
            execution_manager::get_active($quiz->id)->run_key
        );
    }

    /**
     * purge_session forwards run_key/quiz_id/actor/reason and returns the data.
     *
     * @covers ::purge_session
     */
    public function test_purge_session_success(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $captured = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$captured) {
            $captured[] = json_decode($data, true);
            return json_encode([
                'run_key' => 'auto-rk-1',
                'purged' => true,
                'already_purged' => false,
                'objects_deleted' => 3,
                'rows_deleted' => [],
            ]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::purge_session('auto-rk-1', 77, 'proctor-9', 'teacher_request');

        $this->assertTrue($result['success']);
        $this->assertFalse($result['data']['already_purged']);
        $this->assertSame('auto-rk-1', $captured[0]['run_key']);
        $this->assertSame(77, $captured[0]['quiz_id']);
        $this->assertSame('proctor-9', $captured[0]['actor_identity']);
        $this->assertSame('teacher_request', $captured[0]['reason']);
    }

    /**
     * A 409 RUN_NOT_CLOSED maps to the friendly string and keeps the code.
     *
     * @covers ::purge_session
     */
    public function test_purge_session_maps_run_not_closed(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $curlmock = $this->create_curl_mock(['error' => 'RUN_NOT_CLOSED'], 409);
        api_client::set_mock_curl($curlmock);

        $result = api_client::purge_session('auto-rk-1', 77);

        $this->assertFalse($result['success']);
        $this->assertSame('RUN_NOT_CLOSED', $result['error_code']);
        $this->assertSame(
            get_string('sessions_purge_error_not_closed', 'quizaccess_ethiclens'),
            $result['error'],
        );
    }

    /**
     * get_runs_status sends the keys and returns the indexed runs map.
     *
     * @covers ::get_runs_status
     */
    public function test_get_runs_status_returns_map(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $captured = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$captured) {
            $captured[] = json_decode($data, true);
            return json_encode([
                'server_time' => '2026-09-28T10:00:00+00:00',
                'runs' => [
                    'rk-1' => [
                        'run_id' => 'uuid-1',
                        'status' => 'active',
                        'closed_at' => null,
                        'hidden' => false,
                    ],
                ],
                'missing' => ['rk-2'],
            ]);
        });

        api_client::set_mock_curl($curlmock);
        $result = api_client::get_runs_status(['rk-1', 'rk-2']);

        $this->assertTrue($result['success']);
        $this->assertSame('uuid-1', $result['data']['runs']['rk-1']['run_id']);
        $this->assertSame(['rk-2'], $result['data']['missing']);
        $this->assertSame(['rk-1', 'rk-2'], $captured[0]['run_keys']);
    }

    /**
     * The key list is chunked at RUNS_STATUS_MAX_KEYS per request.
     *
     * @covers ::get_runs_status
     */
    public function test_get_runs_status_chunks_by_max_keys(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $captured = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturn(['http_code' => 200]);
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$captured) {
            $captured[] = json_decode($data, true);
            return json_encode(['runs' => [], 'missing' => []]);
        });

        api_client::set_mock_curl($curlmock);
        $keys = [];
        for ($i = 0; $i < api_client::RUNS_STATUS_MAX_KEYS + 1; $i++) {
            $keys[] = 'rk-' . $i;
        }
        $result = api_client::get_runs_status($keys);

        $this->assertTrue($result['success']);
        $this->assertCount(2, $captured);
        $this->assertCount(api_client::RUNS_STATUS_MAX_KEYS, $captured[0]['run_keys']);
        $this->assertCount(1, $captured[1]['run_keys']);
    }

    /**
     * A failed chunk does not discard the chunks that succeeded; its keys are
     * reported unresolved so the caller leaves those rows untouched.
     *
     * @covers ::get_runs_status
     */
    public function test_get_runs_status_applies_partial_chunks(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $captured = [];
        $curlmock = $this->getMockBuilder(\curl::class)
            ->onlyMethods(['post', 'get', 'get_info', 'get_errno', 'setopt'])
            ->getMock();
        $curlmock->method('setopt')->willReturn(true);
        $curlmock->method('get_errno')->willReturn(0);
        $curlmock->method('get_info')->willReturnOnConsecutiveCalls(
            ['http_code' => 200],
            ['http_code' => 500],
        );
        $curlmock->method('post')->willReturnCallback(function ($url, $data) use (&$captured) {
            $captured[] = json_decode($data, true);
            if (count($captured) === 1) {
                return json_encode([
                    'runs' => [
                        'rk-0' => [
                            'run_id' => 'uuid-0',
                            'status' => 'active',
                            'closed_at' => null,
                            'hidden' => false,
                        ],
                    ],
                    'missing' => [],
                ]);
            }
            return json_encode(['error' => 'BOOM']);
        });

        api_client::set_mock_curl($curlmock);
        $keys = [];
        for ($i = 0; $i < api_client::RUNS_STATUS_MAX_KEYS + 1; $i++) {
            $keys[] = 'rk-' . $i;
        }
        $result = api_client::get_runs_status($keys);

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('rk-0', $result['data']['runs']);
        $this->assertContains('rk-' . api_client::RUNS_STATUS_MAX_KEYS, $result['data']['missing']);
    }

    /**
     * A backend failure surfaces as success=false (best-effort caller).
     *
     * @covers ::get_runs_status
     */
    public function test_get_runs_status_fails_on_backend_error(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');

        $curlmock = $this->create_curl_mock(['error' => 'BOOM'], 500);
        api_client::set_mock_curl($curlmock);

        $result = api_client::get_runs_status(['rk-1']);

        $this->assertFalse($result['success']);
    }

    /**
     * The pre-attempt gate is open for an active run (ADR-0026).
     *
     * @covers ::run_gate_state
     */
    public function test_run_gate_state_open_for_active_run(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        api_client::set_mock_curl($this->create_curl_mock([
            'runs' => ['rk-1' => ['status' => 'active']],
            'missing' => [],
            'server_time' => '2026-10-01T00:00:00Z',
        ], 200));

        $this->assertSame('open', api_client::run_gate_state('rk-1'));
    }

    /**
     * A closed run closes the gate.
     *
     * @covers ::run_gate_state
     */
    public function test_run_gate_state_closed_for_closed_run(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        api_client::set_mock_curl($this->create_curl_mock([
            'runs' => ['rk-1' => ['status' => 'closed']],
            'missing' => [],
            'server_time' => '2026-10-01T00:00:00Z',
        ], 200));

        $this->assertSame('closed', api_client::run_gate_state('rk-1'));
    }

    /**
     * A run_key the backend does not know closes the gate (stale/rotated).
     *
     * @covers ::run_gate_state
     */
    public function test_run_gate_state_closed_for_unknown_run(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        api_client::set_mock_curl($this->create_curl_mock([
            'runs' => [],
            'missing' => ['rk-1'],
            'server_time' => '2026-10-01T00:00:00Z',
        ], 200));

        $this->assertSame('closed', api_client::run_gate_state('rk-1'));
    }

    /**
     * A backend failure leaves the gate unknown so the caller fails closed.
     *
     * @covers ::run_gate_state
     */
    public function test_run_gate_state_unknown_on_backend_error(): void {
        set_config('registration_token', 'reg_123', 'quizaccess_ethiclens');
        api_client::set_mock_curl($this->create_curl_mock([], 0, 28));

        $this->assertSame('unknown', api_client::run_gate_state('rk-1', 1));
    }

    /**
     * Purge the SDK build id cache entry so tests always fetch fresh.
     */
    private function purge_sdk_build_id_cache(): void {
        try {
            $cache = \cache::make('quizaccess_ethiclens', 'i18n_metadata');
            $cache->delete('sdk_build_id');
        } catch (\Throwable $exception) {
            debugging('EthicLens: SDK build id cache purge failed: ' . $exception->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
