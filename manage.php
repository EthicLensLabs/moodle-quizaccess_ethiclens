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

/**
 * EthicLens administration page.
 *
 * Provides a dedicated configuration page with two-column layout:
 * - Sidebar (col-md-4): Status card, organization info, support ID
 * - Main content (col-md-8): Registration, claiming, or production info
 *
 * Flow (API v2 - Dual Token System):
 * 1. Not registered: Show register button
 * 2. Demo mode: Registered with reg_token, can test (limited sessions)
 * 3. Production: Claimed with pa_token, full access
 *
 * @package     quizaccess_ethiclens
 * @copyright   2026 onwards, EthicLens S.L.
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author      Isaac Marco Blancas <isaac@ethiclens.com>
 */

require_once(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

// Require site admin.
require_login();
require_capability('moodle/site:config', context_system::instance());

// Set up the page.
$PAGE->set_url('/mod/quiz/accessrule/ethiclens/manage.php');
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('manage', 'quizaccess_ethiclens'));
$PAGE->set_heading(get_string('manage', 'quizaccess_ethiclens'));

// Process form submissions.
$action = optional_param('action', '', PARAM_ALPHA);
$sesskey = optional_param('sesskey', '', PARAM_RAW);
$message = '';
$messagetype = 'info';
$connectionerror = false;

if ($action && confirm_sesskey()) {
    switch ($action) {
        case 'register':
            $result = \quizaccess_ethiclens\api_client::register_instance();
            if ($result['success']) {
                $demomin = (int) floor(\quizaccess_ethiclens\api_client::get_max_demo_session_duration() / 60);
                $message = get_string('register_success', 'quizaccess_ethiclens', $demomin);
                $messagetype = 'success';
                // Auto-refresh status after registration.
                \quizaccess_ethiclens\api_client::refresh_status();
            } else {
                $error = $result['error'] ?? 'Unknown error';
                $message = get_string('register_failed', 'quizaccess_ethiclens', $error);
                $messagetype = 'error';
            }
            break;

        case 'claim':
            $code = required_param('claim_code', PARAM_ALPHANUMEXT);
            if (empty($code)) {
                $message = get_string('claim_invalid_code', 'quizaccess_ethiclens');
                $messagetype = 'error';
            } else {
                $result = \quizaccess_ethiclens\api_client::claim_instance($code);
                if ($result['success']) {
                    $fc = \quizaccess_ethiclens\api_client::get_monthly_free_credits();
                    $message = get_string('claim_success', 'quizaccess_ethiclens', $fc);
                    $messagetype = 'success';
                    // Auto-refresh status after claiming.
                    \quizaccess_ethiclens\api_client::refresh_status();
                } else {
                    $error = $result['error'] ?? 'Unknown error';
                    $message = get_string('claim_failed', 'quizaccess_ethiclens', $error);
                    $messagetype = 'error';
                }
            }
            break;

        case 'refresh':
            $result = \quizaccess_ethiclens\api_client::refresh_status();
            if ($result['success']) {
                if (!empty($result['warning'])) {
                    // Token was revoked — plugin reverted to demo mode successfully.
                    $message = $result['warning'];
                    $messagetype = 'warning';
                } else {
                    $message = get_string('refresh_success', 'quizaccess_ethiclens');
                    $messagetype = 'success';
                }
            } else {
                $error = $result['error'] ?? 'Unknown error';
                $message = get_string('refresh_failed', 'quizaccess_ethiclens', $error);
                $messagetype = 'error';
                $connectionerror = true;
            }
            break;
    }
}

// Auto-refresh on every page load (if registered and no action being processed).
if (empty($action) && \quizaccess_ethiclens\api_client::is_registered()) {
    $refreshresult = \quizaccess_ethiclens\api_client::refresh_status();
    if ($refreshresult['success']) {
        if (!empty($refreshresult['warning'])) {
            // Token was revoked — plugin reverted to demo mode successfully.
            $message = $refreshresult['warning'];
            $messagetype = 'warning';
        }
    } else {
        $error = $refreshresult['error'] ?? 'Unknown error';
        $message = get_string('refresh_failed', 'quizaccess_ethiclens', $error);
        $messagetype = 'error';
        $connectionerror = true;
    }
}

// Get current status using API v2 methods.
$isregistered = \quizaccess_ethiclens\api_client::is_registered();
$isclaimed = \quizaccess_ethiclens\api_client::is_claimed();
$organizationname = \quizaccess_ethiclens\api_client::get_organization_name();
$quotainfo = \quizaccess_ethiclens\api_client::get_quota_info();
$supportid = \quizaccess_ethiclens\api_client::get_support_id();
$demominutes = (int) floor(\quizaccess_ethiclens\api_client::get_max_demo_session_duration() / 60);
$freecredits = \quizaccess_ethiclens\api_client::get_monthly_free_credits();
$portalurl = \quizaccess_ethiclens\api_client::get_portal_url();
$safeportalurl = s($portalurl);

// Output page.
echo $OUTPUT->header();

// Show message if any.
if ($message) {
    echo $OUTPUT->notification($message, $messagetype);
}

// Page intro.
echo html_writer::tag('p', get_string('manage_intro', 'quizaccess_ethiclens'));

// Two-column layout: sidebar (col-md-4) and content (col-md-8).
echo '<div class="row mt-4">';

// Sidebar column (col-md-4).
echo '<div class="col-md-4">';

// Status card.
echo $OUTPUT->heading(get_string('status_heading', 'quizaccess_ethiclens'), 3);

$statuscard = new \quizaccess_ethiclens\output\status_card(
    $isregistered,
    $isclaimed,
    $connectionerror
);
/** @var \quizaccess_ethiclens\output\renderer $renderer */
$renderer = $PAGE->get_renderer('quizaccess_ethiclens');
echo $renderer->render($statuscard);

// Instance info card (support ID + organization in one compact card).
if ($supportid || ($isclaimed && $organizationname)) {
    echo '<div class="card mb-3">';
    echo '<div class="card-body py-2">';
    if ($supportid) {
        $supportrowclass = 'd-flex justify-content-between align-items-center';
        if ($isclaimed && $organizationname) {
            $supportrowclass .= ' mb-1';
        }
        echo '<div class="' . $supportrowclass . '">';
        echo '<span class="text-muted small">' . get_string('support_id_label', 'quizaccess_ethiclens') . '</span>';
        echo '<code>' . s($supportid) . '</code>';
        echo '</div>';
    }
    if ($isclaimed && $organizationname) {
        echo '<div class="d-flex justify-content-between align-items-center">';
        echo '<span class="text-muted small">' . get_string('organization_label', 'quizaccess_ethiclens') . '</span>';
        echo '<strong>' . s($organizationname) . '</strong>';
        echo '</div>';
    }
    echo '</div></div>';
}

echo '</div>'; // End sidebar.

// Main content column (col-md-8).
echo '<div class="col-md-8">';

if (!$isregistered) {
    // Next step: registration.
    echo $OUTPUT->heading(get_string('register_heading', 'quizaccess_ethiclens'), 3);
    echo html_writer::tag('p', get_string('register_intro', 'quizaccess_ethiclens', $demominutes));

    // Connectivity warning with current API URL.
    $apiurl = \quizaccess_ethiclens\api_client::get_api_url();
    echo '<div class="alert alert-warning">';
    echo '<i class="fa fa-exclamation-triangle"></i> ';
    echo get_string('register_connectivity_warning', 'quizaccess_ethiclens', s($apiurl));
    echo '</div>';

    $registerurl = new moodle_url('/mod/quiz/accessrule/ethiclens/manage.php');
    echo '<form method="post" action="' . $registerurl->out(false) . '" class="mb-4">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="register">';
    echo '<button type="submit" class="btn btn-primary">';
    echo '<i class="fa fa-plug"></i> ' . get_string('register_button', 'quizaccess_ethiclens');
    echo '</button>';
    echo '</form>';
} else if ($connectionerror) {
    // Connection error: do not show stale data or next steps.
    // The error message is already shown at the top via $OUTPUT->notification().
    // The status card in the sidebar shows the error badge.
    echo '';
} else if (!$isclaimed) {
    // Next step: claim/link.
    echo $OUTPUT->heading(get_string('claim_heading', 'quizaccess_ethiclens'), 3);
    $claimintroparam = (object) ['minutes' => $demominutes, 'free_credits' => $freecredits];
    echo html_writer::tag('p', get_string('claim_intro', 'quizaccess_ethiclens', $claimintroparam));

    // How to get a claim code.
    echo '<div class="card mb-3">';
    echo '<div class="card-body">';
    echo '<strong>' . get_string('claim_how_to', 'quizaccess_ethiclens') . '</strong>';
    echo '<ol class="mt-2">';
    echo '<li>' . get_string('claim_step1', 'quizaccess_ethiclens', $safeportalurl) . '</li>';
    echo '<li>' . get_string('claim_step2', 'quizaccess_ethiclens') . '</li>';
    echo '<li>' . get_string('claim_step3', 'quizaccess_ethiclens') . '</li>';
    echo '<li>' . get_string('claim_step4', 'quizaccess_ethiclens') . '</li>';
    echo '</ol>';
    echo '<p class="text-muted small mb-0 mt-2">' . get_string('claim_note', 'quizaccess_ethiclens') . '</p>';
    echo '</div></div>';

    // Claim form.
    $claimurl = new moodle_url('/mod/quiz/accessrule/ethiclens/manage.php');
    echo '<form method="post" action="' . $claimurl->out(false) . '" class="form-inline mb-4">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="claim">';
    echo '<div class="form-group mr-2">';
    echo '<label for="claim_code" class="sr-only">' . get_string('claim_code_label', 'quizaccess_ethiclens') . '</label>';
    echo '<input type="text" class="form-control" id="claim_code" name="claim_code" ';
    echo 'placeholder="' . get_string('claim_code_placeholder', 'quizaccess_ethiclens') . '" ';
    echo 'style="width: 200px; text-transform: uppercase;" pattern="[A-Za-z0-9]+" maxlength="10" required>';
    echo '</div>';
    echo '<button type="submit" class="btn btn-primary">';
    echo '<i class="fa fa-link"></i> ' . get_string('claim_button', 'quizaccess_ethiclens');
    echo '</button>';
    echo '</form>';

    // Demo mode tip.
    echo '<div class="alert alert-info">';
    echo '<i class="fa fa-lightbulb-o"></i> ';
    echo get_string('demo_mode_info', 'quizaccess_ethiclens', $demominutes);
    echo '</div>';
} else {
    // All done: show the credit balance.
    echo $OUTPUT->heading(get_string('quota_heading', 'quizaccess_ethiclens'), 3);

    if (!empty($quotainfo)) {
        $monthlyremaining = (int) $quotainfo['monthly_remaining'];
        $purchasedremaining = (int) $quotainfo['purchased_remaining'];
        $monthlycardclass = $purchasedremaining > 0 ? 'col-md-6' : 'col-md-12';

        echo '<div class="row">';

        // Monthly free credits card.
        echo '<div class="' . $monthlycardclass . ' mb-3">';
        echo '<div class="card h-100">';
        echo '<div class="card-body text-center">';
        echo '<h6 class="card-subtitle mb-2 text-muted">' . get_string('quota_monthly', 'quizaccess_ethiclens') . '</h6>';
        echo '<h2 class="card-title mb-1">' . $monthlyremaining . '</h2>';
        // Expires_at is the last day of the month; reset happens on the 1st of next month.
        $resetdate = date('Y-m-d', strtotime($quotainfo['resets_at'] . ' +1 day'));
        $quotaresets = get_string('quota_resets', 'quizaccess_ethiclens', $resetdate);
        echo '<p class="card-text small text-muted mb-0">' . $quotaresets . '</p>';
        echo '</div></div></div>';

        // Purchased credits card (only when purchased credits are available).
        if ($purchasedremaining > 0) {
            echo '<div class="col-md-6 mb-3">';
            echo '<div class="card h-100">';
            echo '<div class="card-body text-center">';
            echo '<h6 class="card-subtitle mb-2 text-muted">' . get_string('quota_purchased', 'quizaccess_ethiclens') . '</h6>';
            echo '<h2 class="card-title mb-1">' . $purchasedremaining . '</h2>';
            $purchaseddesc = get_string('quota_purchased_desc', 'quizaccess_ethiclens');
            echo '<p class="card-text small text-muted mb-0">' . $purchaseddesc . '</p>';
            echo '</div></div></div>';
        }

        echo '</div>'; // End row.

        // Last refresh info.
        if (!empty($quotainfo['last_refresh'])) {
            $lastrefresh = userdate($quotainfo['last_refresh'], get_string('strftimedatetime', 'langconfig'));
            echo '<p class="text-muted small mt-2">';
            echo '<i class="fa fa-clock-o" aria-hidden="true"></i> ';
            echo get_string('quota_last_refresh', 'quizaccess_ethiclens', $lastrefresh);
            echo '</p>';
        }
    } else {
        echo '<div class="alert alert-info">';
        echo '<i class="fa fa-info-circle"></i> ';
        echo get_string('production_ready_info', 'quizaccess_ethiclens', $safeportalurl);
        echo '</div>';
    }
}

echo '</div>'; // End main content.
echo '</div>'; // End row.

// Footer link to plugin settings page.
$settingsurl = new moodle_url('/admin/settings.php', ['section' => 'modsettingsquizcatethiclens']);
echo '<p class="text-muted small mt-4">';
echo '<i class="fa fa-cog" aria-hidden="true"></i> ';
echo get_string('manage_settings_link', 'quizaccess_ethiclens', $settingsurl->out());
echo '</p>';

// Footer link to the customer portal.
echo '<p class="text-muted small">';
echo '<i class="fa fa-external-link" aria-hidden="true"></i> ';
echo html_writer::link(
    $portalurl,
    get_string('portal_heading', 'quizaccess_ethiclens'),
    ['target' => '_blank', 'rel' => 'noopener noreferrer']
);
echo ' &mdash; ' . get_string('portal_desc', 'quizaccess_ethiclens');
echo '</p>';

echo $OUTPUT->footer();
