<?php
/**
 * Formular-Werkzeug: "Pflichtfeld" bei einem Elementor-Formularfeld in ALLEN Seiten/Templates
 * auf einmal entfernen – ohne jedes Formular einzeln im Editor zu öffnen.
 *
 * Bedienung: WP-Admin → Personio API → Abschnitt "Formular-Werkzeug".
 *   1. Testlauf  → zeigt, welche Seiten/Formulare betroffen wären (ändert nichts)
 *   2. Ausführen → speichert die Änderung, sichert vorher den alten Stand
 *   3. Rückgängig → stellt den gesicherten Stand wieder her
 */

if (!defined('ABSPATH')) {
    exit;
}

const PERSONIO_FT_BACKUP_KEY = '_elementor_data_backup_personio_ft';

/**
 * Durchläuft rekursiv alle Elementor-Elemente und setzt required='' beim passenden Formularfeld.
 */
function personio_ft_unrequire_elements(array &$elements, string $field_id, array &$hits): void {
    foreach ($elements as &$el) {
        if (($el['widgetType'] ?? '') === 'form' && !empty($el['settings']['form_fields'])) {
            $form_name = $el['settings']['form_name'] ?? '(ohne Namen)';
            foreach ($el['settings']['form_fields'] as &$field) {
                if (($field['custom_id'] ?? '') === $field_id && !empty($field['required'])) {
                    $field['required'] = '';
                    $hits[] = sprintf("Formular '%s', Feld '%s'", $form_name, wp_strip_all_tags($field['field_label'] ?? $field_id));
                }
            }
            unset($field);
        }
        if (!empty($el['elements']) && is_array($el['elements'])) {
            personio_ft_unrequire_elements($el['elements'], $field_id, $hits);
        }
    }
    unset($el);
}

/**
 * @return array{lines: string[], posts: int, fields: int}
 */
function personio_ft_unrequire(string $field_id, bool $apply): array {
    global $wpdb;

    $post_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT pm.post_id FROM {$wpdb->postmeta} pm
         JOIN {$wpdb->posts} p ON p.ID = pm.post_id
         WHERE pm.meta_key = '_elementor_data'
           AND p.post_type <> 'revision'
           AND pm.meta_value LIKE %s",
        '%' . $wpdb->esc_like('"custom_id":"' . $field_id . '"') . '%'
    ));

    $result = ['lines' => [], 'posts' => 0, 'fields' => 0];

    foreach ($post_ids as $post_id) {
        $raw  = get_post_meta($post_id, '_elementor_data', true);
        $data = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($data)) {
            $result['lines'][] = "⚠️ #$post_id: Elementor-Daten nicht lesbar – übersprungen";
            continue;
        }

        $hits = [];
        personio_ft_unrequire_elements($data, $field_id, $hits);
        if (empty($hits)) {
            continue;
        }

        $result['posts']++;
        $result['fields'] += count($hits);
        $result['lines'][] = sprintf('#%d [%s] %s: %s', $post_id, get_post_type($post_id), get_the_title($post_id), implode('; ', $hits));

        if ($apply) {
            // Nur den allerersten Stand sichern, damit "Rückgängig" immer zum Original zurückführt.
            if (get_post_meta($post_id, PERSONIO_FT_BACKUP_KEY, true) === '') {
                update_post_meta($post_id, PERSONIO_FT_BACKUP_KEY, wp_slash(is_array($raw) ? wp_json_encode($raw) : $raw));
            }
            update_post_meta($post_id, '_elementor_data', wp_slash(wp_json_encode($data)));
        }
    }

    if ($apply && $result['posts'] > 0) {
        personio_ft_clear_elementor_cache();
    }

    personio_log(sprintf('[PersonioAPI][Formular-Werkzeug] %s Feld "%s": %d Feld(er) in %d Seite(n).',
        $apply ? 'Pflichtfeld entfernt' : 'Testlauf', $field_id, $result['fields'], $result['posts']));

    return $result;
}

/**
 * @return array{lines: string[], posts: int, fields: int}
 */
function personio_ft_restore(): array {
    global $wpdb;

    $post_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s",
        PERSONIO_FT_BACKUP_KEY
    ));

    $result = ['lines' => [], 'posts' => 0, 'fields' => 0];
    foreach ($post_ids as $post_id) {
        $backup = get_post_meta($post_id, PERSONIO_FT_BACKUP_KEY, true);
        if ($backup === '' || !is_array(json_decode((string) $backup, true))) {
            $result['lines'][] = "⚠️ #$post_id: Sicherung nicht lesbar – übersprungen";
            continue;
        }
        update_post_meta($post_id, '_elementor_data', wp_slash($backup));
        delete_post_meta($post_id, PERSONIO_FT_BACKUP_KEY);
        $result['posts']++;
        $result['lines'][] = sprintf('#%d [%s] %s: wiederhergestellt', $post_id, get_post_type($post_id), get_the_title($post_id));
    }

    if ($result['posts'] > 0) {
        personio_ft_clear_elementor_cache();
    }
    personio_log(sprintf('[PersonioAPI][Formular-Werkzeug] Rückgängig: %d Seite(n) wiederhergestellt.', $result['posts']));

    return $result;
}

function personio_ft_clear_elementor_cache(): void {
    if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->files_manager)) {
        \Elementor\Plugin::$instance->files_manager->clear_cache();
    }
}

/* -------------------------------------------------------------------------
 * Admin-Oberfläche
 * ---------------------------------------------------------------------- */

function personio_ft_render_section(): void {
    $result = get_transient('personio_ft_result_' . get_current_user_id());
    if ($result) {
        delete_transient('personio_ft_result_' . get_current_user_id());
    }
    $field_id = $result['field_id'] ?? 'gehalt';
    ?>
    <h2 style="margin-top:2em;">🛠️ Formular-Werkzeug: Pflichtfeld entfernen</h2>
    <p>Entfernt bei allen Elementor-Formularen (Seiten und Templates) den Haken „Pflichtfeld“ beim angegebenen Feld.
       Die Feld-ID steht im Elementor-Editor beim Feld unter <em>Erweitert → ID</em>.</p>

    <?php if ($result) : ?>
        <div class="notice <?php echo $result['mode'] === 'test' ? 'notice-info' : 'notice-success'; ?>" style="padding:10px;">
            <p><strong><?php echo esc_html($result['headline']); ?></strong></p>
            <?php if (!empty($result['lines'])) : ?>
                <ul style="list-style:disc;padding-left:20px;">
                    <?php foreach ($result['lines'] as $line) : ?>
                        <li><?php echo esc_html($line); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="personio_ft_unrequire" />
        <?php wp_nonce_field('personio_ft_unrequire'); ?>
        <label for="personio_ft_field_id">Feld-ID:</label>
        <input type="text" id="personio_ft_field_id" name="field_id" value="<?php echo esc_attr($field_id); ?>" />
        <button type="submit" name="mode" value="test" class="button">1. Testlauf (ändert nichts)</button>
        <button type="submit" name="mode" value="apply" class="button button-primary"
                onclick="return confirm('Pflichtfeld bei diesem Feld in ALLEN Formularen entfernen?\nVorher ein Datenbank-Backup machen!');">
            2. Ausführen
        </button>
        <button type="submit" name="mode" value="restore" class="button"
                onclick="return confirm('Alle mit diesem Werkzeug geänderten Seiten auf den gesicherten Stand zurücksetzen?');">
            Rückgängig
        </button>
    </form>
    <?php
}

add_action('admin_post_personio_ft_unrequire', 'personio_ft_handle_request');
function personio_ft_handle_request(): void {
    if (!current_user_can('manage_options')) {
        wp_die('Keine Berechtigung.');
    }
    check_admin_referer('personio_ft_unrequire');

    $mode     = sanitize_key($_POST['mode'] ?? 'test');
    $field_id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) wp_unslash($_POST['field_id'] ?? ''));

    if ($mode === 'restore') {
        $r = personio_ft_restore();
        $headline = $r['posts'] > 0
            ? "↩️ {$r['posts']} Seite(n)/Template(s) wiederhergestellt."
            : 'Keine gesicherten Stände gefunden – nichts zurückzusetzen.';
    } elseif ($field_id === '') {
        $r = ['lines' => [], 'posts' => 0, 'fields' => 0];
        $headline = '❌ Bitte eine Feld-ID angeben.';
    } else {
        $apply = ($mode === 'apply');
        $r = personio_ft_unrequire($field_id, $apply);
        if ($r['fields'] === 0) {
            $headline = "Keine Formularfelder mit ID '$field_id' als Pflichtfeld gefunden.";
        } elseif ($apply) {
            $headline = "✅ Pflichtfeld bei {$r['fields']} Feld(ern) in {$r['posts']} Seite(n)/Template(s) entfernt.";
        } else {
            $headline = "Testlauf: {$r['fields']} Feld(er) in {$r['posts']} Seite(n)/Template(s) würden geändert. Nichts wurde gespeichert.";
        }
    }

    set_transient('personio_ft_result_' . get_current_user_id(), [
        'mode'     => $mode === 'test' ? 'test' : 'done',
        'field_id' => $field_id ?: 'gehalt',
        'headline' => $headline,
        'lines'    => $r['lines'],
    ], 5 * MINUTE_IN_SECONDS);

    wp_safe_redirect(admin_url('admin.php?page=personio-api-dashboard'));
    exit;
}
