<?php
/**
 * Template Name: Gate Check-in & Scanner
 *
 * @package EventPass_Namibia
 */

if (!is_user_logged_in()) {
    wp_redirect(home_url('/login?redirect_to=' . urlencode(home_url('/gate-scanner'))));
    exit;
}

$current_user = wp_get_current_user();
$is_admin     = current_user_can('manage_options');
$is_organiser = in_array('event_organiser', (array)$current_user->roles, true) || in_array('ep_organiser', (array)$current_user->roles, true) || current_user_can('edit_ep_events');
$org_status   = get_user_meta($current_user->ID, '_ep_organiser_status', true);
$active_org   = $is_organiser && !in_array($org_status, ['pending', 'rejected', 'suspended'], true);

$is_gate_staff = in_array('event_gate_staff', (array)$current_user->roles, true) || current_user_can('scan_event_tickets');
$staff_status  = get_user_meta($current_user->ID, '_ep_staff_status', true);
$active_staff  = $is_gate_staff && !in_array($staff_status, ['suspended', 'revoked', 'inactive'], true);

if (!$is_admin && !$active_org && !$active_staff) {
    wp_die(
        '<div style="max-width:560px; margin:80px auto; font-family:-apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif; text-align:center; padding:40px 30px; background:#fff; border-radius:16px; box-shadow:0 10px 30px rgba(0,0,0,0.08); border:1px solid #E2E8F0;">
            <div style="font-size:2.2rem; margin-bottom:0.75rem;">🔒</div>
            <h1 style="color:#0B1B3D; font-size:1.6rem; font-weight:800; margin-bottom:0.5rem;">Authorised Gate Staff Only</h1>
            <p style="color:#64748B; font-size:0.95rem; line-height:1.6; margin-bottom:1.75rem;">
                The Gate Check-In &amp; QR Scanner portal is strictly restricted to approved event organisers, assigned gate staff, and platform administrators.
            </p>
            <a href="' . esc_url(home_url('/customer-dashboard')) . '" style="background:#0B1B3D; color:#fff; padding:10px 22px; border-radius:8px; text-decoration:none; font-weight:700;">Return to My Portal</a>
        </div>',
        'Gate Scanner Access Restricted',
        ['response' => 403]
    );
}

get_header();

// Query published ticketed events from database for gate assignment (filtered by ownership or staff assignment unless Admin)
$scanner_args = [
    'post_type'      => 'ep_event',
    'post_status'    => 'publish',
    'posts_per_page' => -1,
    'orderby'        => 'title',
    'order'          => 'ASC',
    'meta_query'     => [
        'relation' => 'OR',
        [
            'key'     => '_ep_event_type',
            'compare' => 'NOT EXISTS',
        ],
        [
            'key'     => '_ep_event_type',
            'value'   => 'non_ticketed',
            'compare' => '!=',
        ],
    ],
];
if (!$is_admin) {
    if ($active_org) {
        $scanner_args['author'] = $current_user->ID;
    } elseif ($active_staff) {
        $assigned_ids = function_exists('eventpass_get_staff_assigned_event_ids') ? eventpass_get_staff_assigned_event_ids($current_user->ID) : [];
        $scanner_args['post__in'] = !empty($assigned_ids) ? $assigned_ids : [0];
    }
}
$scanner_events = get_posts($scanner_args);
?>

<div class="ep-scanner-wrapper" style="background: var(--ep-navy-deep); min-height: 85vh; padding: 2.5rem 1rem; color: #ffffff;">
    <div style="max-width: 600px; margin: 0 auto;">
        
        <!-- Scanner Header -->
        <div style="text-align: center; margin-bottom: 2rem;">
            <div style="display: inline-flex; align-items: center; gap: 0.5rem; background: rgba(0,180,216,0.15); border: 1px solid rgba(0,180,216,0.3); padding: 0.35rem 0.85rem; border-radius: var(--ep-radius-full); font-size: 0.8rem; font-weight: 700; color: var(--ep-cyan); text-transform: uppercase;">
                <span style="width: 8px; height: 8px; background: #10B981; border-radius: 50%; display: inline-block;"></span>
                EventPass Gate Access Verifier • Real Database REST API
            </div>
            <h1 style="font-size: 1.75rem; font-weight: 800; margin: 0.5rem 0 0.25rem;">Gate Check-In & Scanner</h1>
            <p style="color: #94A3B8; font-size: 0.9rem; margin: 0;">Scan attendee QR codes or enter ticket token to validate entrance against live database</p>
        </div>

        <!-- Event Selector -->
        <div style="background: var(--ep-navy); border: 1px solid rgba(255,255,255,0.1); border-radius: var(--ep-radius-md); padding: 1rem 1.25rem; margin-bottom: 1.5rem;">
            <label style="display: block; font-size: 0.75rem; text-transform: uppercase; color: var(--ep-teal); font-weight: 700; margin-bottom: 0.35rem;">Assigned Event</label>
            <select id="scannerEventSelect" onchange="onEventChanged()" style="width: 100%; padding: 0.6rem; border-radius: 6px; border: 1px solid rgba(255,255,255,0.2); background: var(--ep-navy-deep); color: #fff; font-size: 0.9rem;">
                <?php if (!empty($scanner_events)) : ?>
                    <?php foreach ($scanner_events as $sev) : 
                        $sev_venue = get_post_meta($sev->ID, '_ep_event_venue', true) ?: 'Namibia';
                    ?>
                        <option value="<?php echo esc_attr($sev->ID); ?>">
                            <?php echo esc_html($sev->post_title); ?> (<?php echo esc_html($sev_venue); ?>)
                        </option>
                    <?php endforeach; ?>
                <?php else : ?>
                    <option value="0">No published events found</option>
                <?php endif; ?>
            </select>
        </div>

        <!-- Camera Viewfinder & BookMyShow-Style Result Box -->
        <div id="scannerMainBox" style="background: #000000; border: 2px solid var(--ep-teal); border-radius: var(--ep-radius-lg); overflow: hidden; position: relative; margin-bottom: 1.5rem; box-shadow: 0 10px 25px rgba(0,0,0,0.5);">
            <div id="videoContainer" style="width: 100%; min-height: 300px; position: relative; background: #0F172A;">
                <div id="reader" style="display: none; width: 100%; border: none;"></div>

                <!-- Camera Inactive Standby State -->
                <div id="cameraStandby" style="display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; min-height: 300px; padding: 2.5rem 1.25rem;">
                    <svg width="52" height="52" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" style="color: var(--ep-teal); margin-bottom: 0.75rem;"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle></svg>
                    <p style="font-size: 0.98rem; color: #94A3B8; margin: 0 0 1.25rem;">Optical Camera Viewfinder is in standby mode</p>
                    <button type="button" id="startCameraBtn" onclick="startScannerCamera()" class="ep-btn ep-btn-primary ep-btn-sm">
                        <span>📷 Start Optical Camera Scan</span>
                    </button>
                </div>

                <!-- Large Full-Panel Scan Result Screen (BookMyShow Style) -->
                <div id="scanResultPanel" style="display: none; min-height: 320px; padding: 2rem 1.5rem; text-align: center; flex-direction: column; align-items: center; justify-content: center; animation: slideUp 0.25s ease;">
                    <!-- Dynamically populated via JS from REST API -->
                </div>
            </div>

            <!-- Scanner Controls Footer -->
            <div style="background: rgba(11,27,61,0.95); padding: 0.75rem 1.25rem; display: flex; justify-content: space-between; align-items: center; font-size: 0.85rem;">
                <span id="cameraStatusText" style="color: #94A3B8;">Standby Mode</span>
                <div style="display: flex; gap: 8px;">
                    <button type="button" onclick="stopScannerCamera(false)" id="stopCameraBtn" style="background: #DC2626; border: none; color: #fff; padding: 0.35rem 0.75rem; border-radius: 6px; cursor: pointer; display: none; font-weight: 600;">Stop Camera</button>
                </div>
            </div>
        </div>

        <!-- Manual Ticket Code Input Fallback -->
        <div style="background: var(--ep-navy); border: 1px solid rgba(255,255,255,0.1); border-radius: var(--ep-radius-md); padding: 1.25rem; margin-bottom: 1.5rem;">
            <label style="display: block; font-size: 0.75rem; text-transform: uppercase; color: var(--ep-teal); font-weight: 700; margin-bottom: 0.4rem;">Manual Ticket / QR Token</label>
            <div style="display: flex; gap: 0.5rem;">
                <input type="text" id="manualTicketInput" placeholder="e.g. EP-NAM-VIP-..." style="flex: 1; padding: 0.7rem 0.9rem; border-radius: 6px; border: 1px solid rgba(255,255,255,0.2); background: var(--ep-navy-deep); color: #fff; font-size: 0.95rem; font-family: monospace;">
                <button type="button" onclick="verifyTicketCode(document.getElementById('manualTicketInput').value)" class="ep-btn ep-btn-primary">
                    <span>Verify Pass</span>
                </button>
            </div>
        </div>

        <!-- Gate Statistics Tally -->
        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 1rem; text-align: center; margin-bottom: 2rem;">
            <div style="background: var(--ep-navy); border: 1px solid rgba(255,255,255,0.08); border-radius: var(--ep-radius-md); padding: 1rem;">
                <span style="font-size: 0.75rem; color: #94A3B8; text-transform: uppercase; display: block;">Total Sold</span>
                <span id="totalSoldCount" style="font-size: 1.5rem; font-weight: 800; color: #ffffff;">0</span>
            </div>
            <div style="background: var(--ep-navy); border: 1px solid rgba(255,255,255,0.08); border-radius: var(--ep-radius-md); padding: 1rem;">
                <span style="font-size: 0.75rem; color: var(--ep-success); text-transform: uppercase; display: block;">Checked In</span>
                <span id="checkedInCount" style="font-size: 1.5rem; font-weight: 800; color: #10B981;">0</span>
            </div>
            <div style="background: var(--ep-navy); border: 1px solid rgba(255,255,255,0.08); border-radius: var(--ep-radius-md); padding: 1rem;">
                <span style="font-size: 0.75rem; color: var(--ep-cyan); text-transform: uppercase; display: block;">Remaining</span>
                <span id="remainingCount" style="font-size: 1.5rem; font-weight: 800; color: var(--ep-cyan);">0</span>
            </div>
        </div>

        <!-- Live Attendee Roster & Manual Check-In Desk (Sprint 3) -->
        <div style="background: var(--ep-navy); border: 1px solid rgba(255,255,255,0.12); border-radius: var(--ep-radius-lg); padding: 1.5rem; margin-bottom: 1.5rem;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; flex-wrap: wrap; gap: 0.75rem;">
                <div>
                    <h3 style="margin: 0; font-size: 1.15rem; font-weight: 800; color: #FFFFFF; display: flex; align-items: center; gap: 0.5rem;">
                        <span>📋</span> Gate Attendee Roster
                    </h3>
                    <span style="font-size: 0.8rem; color: #94A3B8;">Search attendee list & perform manual check-ins</span>
                </div>
                <input type="text" id="rosterSearchInput" onkeyup="filterRoster()" placeholder="Search name, phone, or token..." style="padding: 0.5rem 0.85rem; border-radius: 6px; border: 1px solid rgba(255,255,255,0.2); background: var(--ep-navy-deep); color: #fff; font-size: 0.85rem; width: 220px;">
            </div>

            <div style="max-height: 320px; overflow-y: auto; border: 1px solid rgba(255,255,255,0.08); border-radius: 8px;">
                <table style="width: 100%; border-collapse: collapse; font-size: 0.85rem; text-align: left;">
                    <thead style="background: rgba(0,0,0,0.3); position: sticky; top: 0; color: var(--ep-teal);">
                        <tr>
                            <th style="padding: 0.6rem 0.75rem;">Attendee</th>
                            <th style="padding: 0.6rem 0.75rem;">Tier</th>
                            <th style="padding: 0.6rem 0.75rem;">Token</th>
                            <th style="padding: 0.6rem 0.75rem;">Status</th>
                            <th style="padding: 0.6rem 0.75rem; text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody id="rosterTableBody">
                        <tr>
                            <td colspan="5" style="padding: 2rem; text-align: center; color: #94A3B8;">Loading attendee roster...</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
</div>

<style>
#reader {
    width: 100% !important;
    position: relative;
    overflow: hidden;
    background: #000000;
}
#reader video {
    width: 100% !important;
    height: auto !important;
    min-height: 280px;
    max-height: 70vh;
    object-fit: cover !important;
    display: block !important;
}
#reader #qr-shaded-region {
    inset: 0 !important;
    width: 100% !important;
    height: 100% !important;
    box-sizing: border-box !important;
}
@media (max-width: 640px) {
    #reader video {
        min-height: 260px;
        max-height: 62vh;
    }
}
@keyframes scanLine {
    0% { transform: translateY(-100px); }
    50% { transform: translateY(100px); }
    100% { transform: translateY(-100px); }
}
@keyframes slideUp {
    from { opacity: 0; transform: translateY(15px); }
    to { opacity: 1; transform: translateY(0); }
}
</style>

<!-- Enqueue HTML5-QRCode Scanner Library (Self-Contained Local Asset) -->
<script src="<?php echo esc_url(get_template_directory_uri() . '/assets/js/html5-qrcode.min.js'); ?>"></script>

<script>
const REST_SCAN_URL      = '<?php echo esc_url(rest_url('eventpass/v1/scan')); ?>';
const REST_STATS_URL     = '<?php echo esc_url(rest_url('eventpass/v1/gate-stats')); ?>';
const REST_ATTENDEES_URL = '<?php echo esc_url(rest_url('eventpass/v1/event-attendees')); ?>';
const EP_SCANNER_NONCE = '<?php echo esc_js(wp_create_nonce('wp_rest')); ?>';
const EP_TICKET_STATUS = <?php echo wp_json_encode([
    'VALID'        => TicketStatus::VALID,
    'ALREADY_USED' => TicketStatus::ALREADY_USED,
    'USED'         => TicketStatus::USED,
    'SCANNED'      => TicketStatus::SCANNED,
    'CANCELLED'    => TicketStatus::CANCELLED,
    'REFUNDED'     => TicketStatus::REFUNDED,
    'WRONG_EVENT'  => TicketStatus::WRONG_EVENT,
    'FORBIDDEN'    => TicketStatus::FORBIDDEN,
]); ?>;
const EP_TICKET_STATUS_LABELS = <?php echo wp_json_encode(TicketStatus::allLabels()); ?>;

let html5QrCodeScanner = null;
let isScannerActive = false;
let isCooldown = false;
let rosterData = [];

function refreshGateStats() {
    const sel = document.getElementById('scannerEventSelect');
    const eventId = sel ? sel.value : 0;
    fetch(REST_STATS_URL + '?event_id=' + encodeURIComponent(eventId), {
        headers: { 'X-WP-Nonce': EP_SCANNER_NONCE }
    })
        .then(r => r.json())
        .then(data => {
            if (data) {
                document.getElementById('totalSoldCount').textContent = data.total_sold ?? 0;
                document.getElementById('checkedInCount').textContent = data.checked_in ?? 0;
                document.getElementById('remainingCount').textContent = data.remaining ?? 0;
            }
        })
        .catch(() => {});
}

function loadAttendeeRoster() {
    const sel = document.getElementById('scannerEventSelect');
    const eventId = sel ? sel.value : 0;
    const tbody = document.getElementById('rosterTableBody');
    if (!tbody) return;

    if (!eventId || eventId === '0') {
        tbody.innerHTML = '<tr><td colspan="5" style="padding: 1.5rem; text-align: center; color: #94A3B8;">No event selected.</td></tr>';
        return;
    }
    tbody.innerHTML = '<tr><td colspan="5" style="padding: 1.5rem; text-align: center; color: #94A3B8;">Fetching live attendee roster...</td></tr>';
    
    fetch(REST_ATTENDEES_URL + '?event_id=' + encodeURIComponent(eventId), {
        headers: { 'X-WP-Nonce': EP_SCANNER_NONCE }
    })
        .then(r => r.json())
        .then(data => {
            rosterData = (data && data.attendees) ? data.attendees : [];
            renderRoster(rosterData);
        })
        .catch(err => {
            tbody.innerHTML = '<tr><td colspan="5" style="padding: 1.5rem; text-align: center; color: #EF4444;">Failed to load roster.</td></tr>';
        });
}

function renderRoster(list) {
    const tbody = document.getElementById('rosterTableBody');
    if (!tbody) return;

    if (!list || list.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" style="padding: 1.5rem; text-align: center; color: #94A3B8;">No tickets found for this event.</td></tr>';
        return;
    }

    tbody.innerHTML = list.map(item => {
        const isVoided    = (item.status === EP_TICKET_STATUS.CANCELLED || item.status === EP_TICKET_STATUS.REFUNDED);
        const isCheckedIn = !isVoided && (item.status === EP_TICKET_STATUS.ALREADY_USED || item.status === EP_TICKET_STATUS.USED || item.status === EP_TICKET_STATUS.SCANNED || Boolean(item.scanned_at));
        const friendlyLabel = item.status_label || EP_TICKET_STATUS_LABELS[item.status] || 'Valid Pass';

        let statusBadge = `<span style="background: rgba(56, 189, 248, 0.2); color: var(--ep-cyan); padding: 2px 8px; border-radius: 4px; font-weight: 700; font-size: 0.75rem;">${escapeHtml(friendlyLabel)}</span>`;
        let actionBtn   = `<button type="button" onclick="manualCheckIn('${escapeHtml(item.token)}')" class="ep-btn ep-btn-sm" style="padding: 0.25rem 0.65rem; font-size: 0.75rem; background: var(--ep-teal); color: var(--ep-navy-deep); font-weight: 700; border-radius: 4px; border: none; cursor: pointer;">Check In</button>`;

        if (isVoided) {
            statusBadge = `<span style="background: rgba(239, 68, 68, 0.2); color: #FCA5A5; padding: 2px 8px; border-radius: 4px; font-weight: 700; font-size: 0.75rem;">${escapeHtml(friendlyLabel)}</span>`;
            actionBtn   = `<span style="font-size: 0.75rem; color: #94A3B8;">✕ Voided</span>`;
        } else if (isCheckedIn) {
            statusBadge = `<span style="background: rgba(16, 185, 129, 0.2); color: #10B981; padding: 2px 8px; border-radius: 4px; font-weight: 700; font-size: 0.75rem;">Checked In</span>`;
            actionBtn   = `<span style="font-size: 0.75rem; color: #94A3B8;">✓ ${item.scanned_at ? escapeHtml(item.scanned_at.substring(11, 16)) : 'Scanned'}</span>`;
        }

        return `
            <tr style="border-bottom: 1px solid rgba(255,255,255,0.05);">
                <td style="padding: 0.6rem 0.75rem;">
                    <div style="font-weight: 700; color: #FFFFFF;">${escapeHtml(item.holder)}</div>
                    <div style="font-size: 0.75rem; color: #94A3B8;">${escapeHtml(item.email || item.phone || '')}</div>
                </td>
                <td style="padding: 0.6rem 0.75rem; color: #CBD5E1; text-transform: capitalize;">${escapeHtml(item.tier)}</td>
                <td style="padding: 0.6rem 0.75rem;"><code style="color: var(--ep-gold); font-size: 0.8rem;">${escapeHtml(item.token)}</code></td>
                <td style="padding: 0.6rem 0.75rem;">${statusBadge}</td>
                <td style="padding: 0.6rem 0.75rem; text-align: right;">${actionBtn}</td>
            </tr>
        `;
    }).join('');
}

function filterRoster() {
    const q = (document.getElementById('rosterSearchInput').value || '').toLowerCase().trim();
    if (!q) {
        renderRoster(rosterData);
        return;
    }
    const filtered = rosterData.filter(item => {
        return (item.holder && item.holder.toLowerCase().includes(q)) ||
               (item.token && item.token.toLowerCase().includes(q)) ||
               (item.email && item.email.toLowerCase().includes(q)) ||
               (item.phone && item.phone.toLowerCase().includes(q)) ||
               (item.tier && item.tier.toLowerCase().includes(q));
    });
    renderRoster(filtered);
}

function manualCheckIn(token) {
    if (!token) return;
    document.getElementById('manualTicketInput').value = token;
    verifyTicketCode(token);
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function onEventChanged() {
    refreshGateStats();
    loadAttendeeRoster();
}

document.addEventListener('DOMContentLoaded', () => {
    refreshGateStats();
    loadAttendeeRoster();
});

function startScannerCamera() {
    const standby     = document.getElementById('cameraStandby');
    const readerEl    = document.getElementById('reader');
    const resultPanel = document.getElementById('scanResultPanel');
    const statusTxt   = document.getElementById('cameraStatusText');

    if (typeof Html5Qrcode === 'undefined') {
        alert('Scanner engine library not loaded. Please refresh the page.');
        return;
    }

    isCooldown = false;
    if (resultPanel) resultPanel.style.display = 'none';
    readerEl.style.display = 'block';
    standby.style.display  = 'none';

    if (!html5QrCodeScanner) {
        html5QrCodeScanner = new Html5Qrcode("reader");
    }

    const config = {
        fps: 10,
        qrbox: function (viewfinderWidth, viewfinderHeight) {
            const minEdge = Math.min(viewfinderWidth, viewfinderHeight);
            const boxSize = Math.max(160, Math.min(300, Math.floor(minEdge * 0.68)));
            return { width: boxSize, height: boxSize };
        }
    };

    statusTxt.textContent = 'Requesting camera permissions...';

    html5QrCodeScanner.start(
        { facingMode: "environment" },
        config,
        (decodedText, decodedResult) => {
            if (isCooldown) return;
            isCooldown = true;

            // Normalize token if pass contains full URL
            let token = decodedText.trim();
            if (token.includes('token=')) {
                const match = token.match(/token=([A-Z0-9\-]+)/i);
                if (match) token = match[1];
            } else if (token.includes('code=')) {
                const match = token.match(/code=([A-Z0-9\-]+)/i);
                if (match) token = match[1];
            }

            // BookMyShow-style UX: immediately stop/close camera on scan and validate
            statusTxt.textContent = 'Ticket Scanned • Validating...';
            stopScannerCamera(true).finally(() => {
                verifyTicketCode(token);
            });
        },
        (errorMessage) => {
            // Frame parsing callback (no QR in current frame)
        }
    ).then(() => {
        isScannerActive = true;
        standby.style.display = 'none';
        if (resultPanel) resultPanel.style.display = 'none';
        readerEl.style.display = 'block';
        statusTxt.textContent = 'Camera Active - Point at Ticket QR Code';
        const startBtn = document.getElementById('startCameraBtn');
        if (startBtn) startBtn.style.display = 'none';
        document.getElementById('stopCameraBtn').style.display = 'inline-block';
    }).catch(err => {
        statusTxt.textContent = 'Camera access blocked';
        readerEl.style.display = 'none';
        standby.style.display = 'flex';
        standby.innerHTML = `
            <div style="color: #EF4444; font-size: 0.95rem; margin-bottom: 0.75rem;">
                <strong>Camera Permission Denied or Unavailable</strong>
            </div>
            <p style="font-size: 0.85rem; color: #94A3B8; margin-bottom: 1rem;">
                ${escapeHtml(err ? String(err) : 'Please grant camera access in your browser settings to scan QR passes.')}
            </p>
            <button type="button" id="startCameraBtn" onclick="startScannerCamera()" class="ep-btn ep-btn-primary ep-btn-sm">
                <span>Retry Camera Permission</span>
            </button>
        `;
    });
}

function stopScannerCamera(keepResultVisible = false) {
    const readerEl    = document.getElementById('reader');
    const standby     = document.getElementById('cameraStandby');
    const statusTxt   = document.getElementById('cameraStatusText');
    const stopBtn     = document.getElementById('stopCameraBtn');
    const resultPanel = document.getElementById('scanResultPanel');

    const finalizeStop = () => {
        isScannerActive = false;
        if (readerEl) readerEl.style.display = 'none';
        if (stopBtn) stopBtn.style.display = 'none';
        if (!keepResultVisible) {
            if (resultPanel) resultPanel.style.display = 'none';
            if (standby) standby.style.display = 'flex';
            if (statusTxt) statusTxt.textContent = 'Standby Mode';
            const startBtn = document.getElementById('startCameraBtn');
            if (startBtn) startBtn.style.display = 'inline-block';
        }
    };

    if (html5QrCodeScanner && isScannerActive) {
        return html5QrCodeScanner.stop().then(finalizeStop).catch(() => {
            finalizeStop();
        });
    }
    finalizeStop();
    return Promise.resolve();
}

function scanNextTicket() {
    isCooldown = false;
    const manualInput = document.getElementById('manualTicketInput');
    if (manualInput) manualInput.value = '';
    const resultPanel = document.getElementById('scanResultPanel');
    if (resultPanel) resultPanel.style.display = 'none';
    startScannerCamera();
}

function resetToStandby() {
    isCooldown = false;
    stopScannerCamera(false);
}

function renderScanResultScreen(opts) {
    const panel      = document.getElementById('scanResultPanel');
    const standby    = document.getElementById('cameraStandby');
    const readerEl   = document.getElementById('reader');
    const statusTxt  = document.getElementById('cameraStatusText');
    const mainBox    = document.getElementById('scannerMainBox');

    if (standby) standby.style.display = 'none';
    if (readerEl) readerEl.style.display = 'none';
    if (statusTxt) statusTxt.textContent = opts.footerStatus || 'Scan Completed';

    panel.style.display    = 'flex';
    panel.style.background = opts.bg;
    panel.style.color      = opts.color;

    if (mainBox) {
        mainBox.style.borderColor = opts.border;
        mainBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    panel.innerHTML = `
        <div style="width: 100%; max-width: 460px; margin: 0 auto;">
            <div style="width: 76px; height: 76px; border-radius: 50%; background: ${opts.iconBg}; color: ${opts.iconColor}; display: flex; align-items: center; justify-content: center; font-size: 2.5rem; margin: 0 auto 1rem; box-shadow: 0 8px 20px rgba(0,0,0,0.08);">
                ${opts.icon}
            </div>
            <span style="display: inline-block; font-size: 0.75rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.8px; padding: 0.25rem 0.75rem; border-radius: 999px; background: ${opts.badgeBg}; color: ${opts.badgeColor}; margin-bottom: 0.5rem;">
                ${escapeHtml(opts.badgeText)}
            </span>
            <h2 style="margin: 0.25rem 0 0.75rem; font-size: clamp(1.45rem, 3.5vw, 1.85rem); font-weight: 900; line-height: 1.2;">
                ${escapeHtml(opts.title)}
            </h2>
            <div style="background: rgba(255,255,255,0.75); border: 1px solid rgba(0,0,0,0.08); border-radius: 12px; padding: 1rem 1.15rem; margin-bottom: 1.5rem; text-align: left; font-size: 0.95rem; line-height: 1.6;">
                ${opts.detailsHtml}
            </div>
            <div style="display: flex; flex-direction: column; gap: 0.65rem; align-items: center;">
                <button type="button" onclick="scanNextTicket()" class="ep-btn ep-btn-primary ep-btn-lg" style="width: 100%; justify-content: center; font-size: 1.05rem; font-weight: 800; padding: 0.9rem 1.5rem; box-shadow: 0 8px 20px rgba(11,27,61,0.18);">
                    <span>📷 Scan Next Ticket</span>
                </button>
                <button type="button" onclick="resetToStandby()" style="background: none; border: none; color: inherit; opacity: 0.75; font-size: 0.82rem; font-weight: 700; cursor: pointer; text-decoration: underline; padding: 0.25rem;">
                    Return to Standby
                </button>
            </div>
        </div>
    `;
}

function verifyTicketCode(code) {
    code = (code || '').trim().toUpperCase();

    if (!code) {
        renderScanResultScreen({
            bg: '#FEF2F2',
            border: '#EF4444',
            color: '#991B1B',
            iconBg: '#FEE2E2',
            iconColor: '#DC2626',
            icon: '❌',
            badgeBg: '#FEE2E2',
            badgeColor: '#991B1B',
            badgeText: 'Missing Code',
            title: 'NO TICKET CODE',
            footerStatus: 'Invalid Input',
            detailsHtml: `<p style="margin:0;">Please scan a QR pass or enter a valid ticket token.</p>`
        });
        return;
    }

    // Show immediate verifying state inside the full panel
    const panel     = document.getElementById('scanResultPanel');
    const standby   = document.getElementById('cameraStandby');
    const readerEl  = document.getElementById('reader');
    const statusTxt = document.getElementById('cameraStatusText');
    if (standby) standby.style.display = 'none';
    if (readerEl) readerEl.style.display = 'none';
    if (statusTxt) statusTxt.textContent = 'Validating Ticket...';
    if (panel) {
        panel.style.display    = 'flex';
        panel.style.background = '#0F172A';
        panel.style.color      = '#FFFFFF';
        panel.innerHTML = `
            <div style="text-align: center;">
                <div style="font-size: 2.25rem; margin-bottom: 0.75rem;">⏳</div>
                <h3 style="margin: 0 0 0.35rem; font-size: 1.3rem; font-weight: 800;">Validating Ticket...</h3>
                <p style="margin: 0; color: #94A3B8; font-size: 0.9rem;">Checking live database for <code>${escapeHtml(code)}</code></p>
            </div>
        `;
    }

    const eventId = document.getElementById('scannerEventSelect').value;

    fetch(REST_SCAN_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': EP_SCANNER_NONCE },
        body: JSON.stringify({ code: code, event_id: parseInt(eventId, 10) || 0 })
    })
    .then(async res => {
        let data = null;
        try {
            data = await res.json();
        } catch (e) {
            data = null;
        }
        if (!res.ok) {
            const errMsg = (data && data.message)
                ? data.message
                : (res.status === 401 || res.status === 403
                    ? 'Session expired or unauthorized. Please sign in again to continue scanning.'
                    : `Server error (HTTP ${res.status}). Please retry.`);
            throw new Error(errMsg);
        }
        if (!data || !data.result) {
            throw new Error('Unexpected response from ticket verification server.');
        }
        return data;
    })
    .then(data => {
        if (data.result === 'valid') {
            renderScanResultScreen({
                bg: '#ECFDF5',
                border: '#10B981',
                color: '#064E3B',
                iconBg: '#D1FAE5',
                iconColor: '#059669',
                icon: '✅',
                badgeBg: '#D1FAE5',
                badgeColor: '#047857',
                badgeText: 'Ticket Scanned • Verified',
                title: 'ENTRY APPROVED',
                footerStatus: 'Entry Approved • Camera Closed',
                detailsHtml: `
                    <div style="display:flex; justify-content:space-between; margin-bottom:0.4rem;"><span>Attendee:</span><strong>${escapeHtml(data.holder)}</strong></div>
                    <div style="display:flex; justify-content:space-between; margin-bottom:0.4rem;"><span>Ticket Tier:</span><strong>${escapeHtml(data.tier)}</strong></div>
                    <div style="display:flex; justify-content:space-between; margin-bottom:0.4rem;"><span>Pass Token:</span><code>${escapeHtml(code)}</code></div>
                    <div style="display:flex; justify-content:space-between;"><span>Checked In:</span><strong>${escapeHtml(data.approved_at || 'Just Now')}</strong></div>
                `
            });
            refreshGateStats();
            loadAttendeeRoster();
        } else if (data.result === EP_TICKET_STATUS.ALREADY_USED) {
            renderScanResultScreen({
                bg: '#FFFBEB',
                border: '#F59E0B',
                color: '#78350F',
                iconBg: '#FEF3C7',
                iconColor: '#D97706',
                icon: '⚠️',
                badgeBg: '#FEE2E2',
                badgeColor: '#B91C1C',
                badgeText: 'Duplicate Scan • Deny Entry',
                title: 'ALREADY USED',
                footerStatus: 'Duplicate Rejected • Camera Closed',
                detailsHtml: `
                    <div style="display:flex; justify-content:space-between; margin-bottom:0.4rem;"><span>Attendee:</span><strong>${escapeHtml(data.holder)}</strong></div>
                    <div style="display:flex; justify-content:space-between; margin-bottom:0.4rem;"><span>Ticket Tier:</span><strong>${escapeHtml(data.tier)}</strong></div>
                    <div style="display:flex; justify-content:space-between; margin-bottom:0.4rem;"><span>Pass Token:</span><code>${escapeHtml(code)}</code></div>
                    <div style="display:flex; justify-content:space-between; color:#B91C1C;"><span>First Scanned:</span><strong>${escapeHtml(data.scanned_at || 'Earlier')}</strong></div>
                `
            });
        } else if (data.result === EP_TICKET_STATUS.WRONG_EVENT) {
            renderScanResultScreen({
                bg: '#FFFBEB',
                border: '#F59E0B',
                color: '#78350F',
                iconBg: '#FEF3C7',
                iconColor: '#D97706',
                icon: '⛔',
                badgeBg: '#FEF3C7',
                badgeColor: '#92400E',
                badgeText: 'Wrong Event Gate',
                title: 'WRONG EVENT',
                footerStatus: 'Wrong Event • Camera Closed',
                detailsHtml: `<p style="margin:0;">${escapeHtml(data.message || 'This pass belongs to another event.')}</p>`
            });
        } else {
            // Invalid or cancelled/refunded
            renderScanResultScreen({
                bg: '#FEF2F2',
                border: '#EF4444',
                color: '#7F1D1D',
                iconBg: '#FEE2E2',
                iconColor: '#DC2626',
                icon: '❌',
                badgeBg: '#FEE2E2',
                badgeColor: '#991B1B',
                badgeText: 'Access Denied',
                title: data.title || 'INVALID PASS',
                footerStatus: 'Invalid Pass • Camera Closed',
                detailsHtml: `<p style="margin:0;">${escapeHtml(data.message || 'Ticket code could not be verified in database.')}</p>`
            });
        }
    })
    .catch(err => {
        renderScanResultScreen({
            bg: '#FEF2F2',
            border: '#EF4444',
            color: '#7F1D1D',
            iconBg: '#FEE2E2',
            iconColor: '#DC2626',
            icon: '📡',
            badgeBg: '#FEE2E2',
            badgeColor: '#991B1B',
            badgeText: 'Connection / Auth Error',
            title: 'VERIFICATION FAILED',
            footerStatus: 'Error • Camera Closed',
            detailsHtml: `<p style="margin:0;">${escapeHtml(err && err.message ? err.message : 'Network or server communication error.')}</p>`
        });
    });
}
</script>

<?php get_footer(); ?>
