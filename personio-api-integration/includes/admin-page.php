<?php
// Schutz vor direktem Zugriff
if (!defined('ABSPATH')) {
    exit;
}

// === Admin-Menü hinzufügen ===
add_action('admin_menu', 'personio_api_add_admin_menu');
function personio_api_add_admin_menu() {
    personio_log('[PersonioAPI] Admin-Menü wird hinzugefügt.');
    add_menu_page(
        'Personio API',
        'Personio API',
        'manage_options',
        'personio-api-dashboard',
        'personio_api_render_admin_page',
        'dashicons-rest-api',
        90
    );
}

// === Admin-Seite anzeigen ===
function personio_api_render_admin_page() {
    if (!current_user_can('manage_options')) {
        personio_log('[PersonioAPI] Zugriff verweigert: kein manage_options Recht.');
        return;
    }

    if (isset($_GET['personio_token_refreshed'])) {
        if ($_GET['personio_token_refreshed'] === '1') {
            echo '<div class="notice notice-success is-dismissible"><p>✅ Token erfolgreich erneuert.</p></div>';
            personio_log('[PersonioAPI] Token wurde erfolgreich manuell erneuert.');
        } else {
            echo '<div class="notice notice-error is-dismissible"><p>❌ Fehler beim Erneuern des Tokens.</p></div>';
            personio_log('[PersonioAPI] Fehler beim manuellen Erneuern des Tokens.');
        }
    }

    $token = get_transient('personio_access_token');
    $token_status = $token ? '✅ Token vorhanden' : '❌ Kein Token gespeichert';
    $transient_timeout = get_option('_transient_timeout_personio_access_token');
    $expires_at = $transient_timeout ? date('Y-m-d H:i:s', $transient_timeout) : '–';

    $jobs = get_transient('personio_job_map');
    $jobs_count = is_array($jobs) ? count($jobs) : 0;

    ?>
    <div class="wrap">
        <h1>🔐 Personio API Status</h1>
        <table class="widefat">
            <thead><tr><th>Eigenschaft</th><th>Wert</th></tr></thead>
            <tbody>
                <tr><td>Status</td><td><?php echo esc_html($token_status); ?></td></tr>
                <tr><td>Token</td><td><code><?php echo esc_html($token ?: '–'); ?></code></td></tr>
                <tr><td>Gültig bis</td><td><?php echo esc_html($expires_at); ?></td></tr>
                <tr><td>Anzahl Jobs</td><td><?php echo esc_html($jobs_count); ?></td></tr>
            </tbody>
        </table>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top: 20px;">
            <input type="hidden" name="action" value="personio_api_refresh_token" />
            <?php wp_nonce_field('personio_api_refresh_token'); ?>
            <button type="submit" class="button button-primary">Token & Jobliste aktualisieren</button>
        </form>

        <p style="margin-top:2em;">📌 Das Token wird automatisch bei Formular-Submission erneuert.</p>

        <?php if ($jobs_count > 0) : ?>
            <h2 style="margin-top:2em;">📋 Aktuelle Jobs</h2>
            <ul style="padding-left:20px;">
                <?php foreach ($jobs as $id => $name): ?>
                    <li><strong>[<?php echo esc_html($id); ?>]</strong> <?php echo esc_html($name); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p style="color:#c00;">⚠️ Noch keine Jobs geladen.</p>
        <?php endif; ?>

        <?php if (function_exists('personio_ft_render_section')) { personio_ft_render_section(); } ?>
    </div>
    <?php
}

// === Admin-Aktion: Token manuell erneuern ===
add_action('admin_post_personio_api_refresh_token', 'personio_api_handle_token_refresh');
function personio_api_handle_token_refresh() {
    personio_log('[PersonioAPI] Manuelle Token-Erneuerung gestartet.');

    if (!current_user_can('manage_options')) {
        personio_log('[PersonioAPI][Fehler] Keine Berechtigung zum Token erneuern.');
        wp_die('Keine Berechtigung.');
    }

    check_admin_referer('personio_api_refresh_token');

    delete_transient('personio_access_token');
    delete_transient('personio_job_map');

    $new_token = get_personio_access_token();
    $jobs = $new_token ? personio_api_fetch_and_store_jobs() : false;

    $success = $new_token && $jobs;

    if ($success) {
        personio_log('[PersonioAPI] Token und Jobs erfolgreich manuell erneuert.');
    } else {
        personio_log('[PersonioAPI][Fehler] Fehler bei manueller Token- oder Job-Aktualisierung.');
    }

    wp_redirect(add_query_arg(
        'personio_token_refreshed',
        $success ? '1' : '0',
        admin_url('admin.php?page=personio-api-dashboard')
    ));
    exit;
}
