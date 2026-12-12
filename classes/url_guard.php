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
 * Guards browser redirects whose target comes from a backend response.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */
class url_guard {
    /**
     * Whether a dashboard URL is safe to redirect to.
     *
     * The backend returns a dashboard URL; the plugin must not redirect to it
     * unless its scheme, host and effective port match the configured
     * frontend_url. The path is ignored because the backend builds the
     * dashboard path and fragment from the same frontend. Future work: allow
     * extra hosts through a trusted_dashboard_hosts setting.
     *
     * @param string $url Candidate dashboard URL.
     * @return bool True when the URL belongs to the configured frontend.
     */
    public static function is_trusted_dashboard_url(string $url): bool {
        $allowed = self::parse_http_url(api_client::get_frontend_url());
        $target = self::parse_http_url($url);
        if ($allowed === null || $target === null) {
            return false;
        }

        return $allowed['scheme'] === $target['scheme']
            && $allowed['host'] === $target['host']
            && $allowed['port'] === $target['port'];
    }

    /**
     * Parse an absolute http(s) URL into scheme, host and effective port.
     *
     * @param string $url URL to parse.
     * @return array{scheme: string, host: string, port: int}|null
     */
    private static function parse_http_url(string $url): ?array {
        // Reject empty values, backslashes, whitespace and control characters
        // that browsers may normalise into a different origin.
        if ($url === '' || preg_match('/[\\\\\s\x00-\x1F\x7F]/', $url)) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        return [
            'scheme' => $scheme,
            'host' => strtolower((string) $parts['host']),
            'port' => $port,
        ];
    }
}
