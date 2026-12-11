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

namespace quizaccess_ethiclens\output;

use renderable;
use renderer_base;
use templatable;
use stdClass;
use moodle_url;

/**
 * Status card renderable.
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */
class status_card implements renderable, templatable {
    /** @var bool Whether instance is registered */
    protected $isregistered;

    /** @var bool Whether instance is verified */
    protected $isverified;

    /** @var bool Whether there was a connection error on last refresh */
    protected $connectionerror;

    /**
     * Constructor.
     *
     * @param bool $isregistered
     * @param bool $isverified
     * @param bool $connectionerror Whether the last status refresh failed
     */
    public function __construct(bool $isregistered, bool $isverified, bool $connectionerror = false) {
        $this->isregistered = $isregistered;
        $this->isverified = $isverified;
        $this->connectionerror = $connectionerror;
    }

    /**
     * Export data for template.
     *
     * @param renderer_base $output
     * @return stdClass
     */
    public function export_for_template(renderer_base $output): stdClass {
        global $CFG;

        $data = new stdClass();
        $data->isregistered = $this->isregistered;
        $data->isverified = $this->isverified;
        $data->connectionerror = $this->connectionerror;

        // Check if we're on Bootstrap 5 (Moodle 5.0+).
        // In Moodle 4.x, $CFG->version starts with 2024... In 5.0 it will be 2025...
        $data->bs5 = ($CFG->version >= 2025000000);

        // Calculate demo minutes from config for dynamic strings.
        $demominutes = (int) floor(\quizaccess_ethiclens\api_client::get_max_demo_session_duration() / 60);
        $freecredits = \quizaccess_ethiclens\api_client::get_monthly_free_credits();

        // Pre-render HTML strings that contain formatting.
        // status_demo_info uses {$a->minutes} and {$a->free_credits}.
        $demoinfoparam = (object) ['minutes' => $demominutes, 'free_credits' => $freecredits];
        $data->status_demo_badge_text = get_string('status_demo_badge', 'quizaccess_ethiclens', $demominutes);
        $data->status_demo_info = get_string('status_demo_info', 'quizaccess_ethiclens', $demoinfoparam);
        // Status_verified_info uses {$a} (scalar) for free_credits.
        $data->status_verified_info = get_string('status_verified_info', 'quizaccess_ethiclens', $freecredits);

        // Refresh URL.
        $data->refreshurl = (new moodle_url('/mod/quiz/accessrule/ethiclens/manage.php', [
            'action' => 'refresh',
            'sesskey' => sesskey(),
        ]))->out(false);

        return $data;
    }
}
