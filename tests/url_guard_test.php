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
 * Unit tests for the dashboard redirect guard.
 *
 * @package    quizaccess_ethiclens
 * @copyright  2026 onwards, EthicLens S.L.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 *
 * @coversDefaultClass \quizaccess_ethiclens\url_guard
 */
final class url_guard_test extends \advanced_testcase {
    /**
     * Configure a known frontend URL for each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('frontend_url', 'https://app.example.com', 'quizaccess_ethiclens');
    }

    /**
     * A dashboard URL on the configured origin is trusted.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_accepts_matching_origin(): void {
        $this->assertTrue(url_guard::is_trusted_dashboard_url(
            'https://app.example.com/proctor/#code=abc'
        ));
    }

    /**
     * Host casing and the default HTTPS port are normalised.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_accepts_uppercase_host_and_default_port(): void {
        $this->assertTrue(url_guard::is_trusted_dashboard_url(
            'https://APP.EXAMPLE.COM:443/proctor/'
        ));
    }

    /**
     * A different host is rejected.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_rejects_other_host(): void {
        $this->assertFalse(url_guard::is_trusted_dashboard_url('https://evil.example.com/'));
    }

    /**
     * A host that only shares a suffix is rejected.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_rejects_suffix_host(): void {
        $this->assertFalse(url_guard::is_trusted_dashboard_url(
            'https://app.example.com.evil.com/'
        ));
    }

    /**
     * A scheme downgrade is rejected.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_rejects_scheme_mismatch(): void {
        $this->assertFalse(url_guard::is_trusted_dashboard_url('http://app.example.com/'));
    }

    /**
     * A non-default port is rejected.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_rejects_port_mismatch(): void {
        $this->assertFalse(url_guard::is_trusted_dashboard_url(
            'https://app.example.com:8443/'
        ));
    }

    /**
     * Userinfo in the authority is rejected.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_rejects_userinfo(): void {
        $this->assertFalse(url_guard::is_trusted_dashboard_url(
            'https://user@app.example.com/'
        ));
    }

    /**
     * A scheme-relative URL is rejected.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_rejects_scheme_relative_url(): void {
        $this->assertFalse(url_guard::is_trusted_dashboard_url('//app.example.com/'));
    }

    /**
     * A non-http scheme is rejected.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_rejects_non_http_scheme(): void {
        $this->assertFalse(url_guard::is_trusted_dashboard_url('javascript:alert(1)'));
    }

    /**
     * A backslash in the URL is rejected.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_rejects_backslash(): void {
        $this->assertFalse(url_guard::is_trusted_dashboard_url(
            'https://app.example.com\\@evil.com/'
        ));
    }

    /**
     * The path of the configured frontend URL is ignored.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_ignores_frontend_path_and_trailing_slash(): void {
        set_config('frontend_url', 'https://app.example.com/base/', 'quizaccess_ethiclens');
        $this->assertTrue(url_guard::is_trusted_dashboard_url('https://app.example.com/proctor/'));
    }

    /**
     * An unparseable frontend URL fails closed.
     *
     * @covers ::is_trusted_dashboard_url
     */
    public function test_fails_closed_when_frontend_is_invalid(): void {
        set_config('frontend_url', 'not a url', 'quizaccess_ethiclens');
        $this->assertFalse(url_guard::is_trusted_dashboard_url('https://app.example.com/'));
    }
}
