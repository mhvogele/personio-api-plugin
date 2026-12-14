<?php
/**
 * Entfernt "Pflichtfeld" bei einem Elementor-Formularfeld in ALLEN Seiten/Templates.
 *
 * Aufruf (auf dem Server, im WordPress-Verzeichnis):
 *   wp eval-file unrequire-field.php                 → Testlauf, ändert nichts
 *   wp eval-file unrequire-field.php -- apply        → Änderungen speichern
 *
 * Optional anderes Feld:  wp eval-file unrequire-field.php -- apply feld_id=eintritt
 *
 * Vor jeder Änderung wird der alte Stand in der Post-Meta
 * "_elementor_data_backup_unrequire" gesichert.
 */

if (!defined('ABSPATH')) {
    exit;
}

$apply    = in_array('apply', $args ?? [], true);
$field_id = 'gehalt';
foreach ($args ?? [] as $arg) {
    if (strpos($arg, 'feld_id=') === 0) {
        $field_id = substr($arg, 8);
    }
}

echo ($apply ? '>>> ÄNDERN' : '>>> TESTLAUF (nichts wird gespeichert)') . " – Feld-ID: '$field_id'\n\n";

/**
 * Durchläuft rekursiv alle Elementor-Elemente und setzt required='' beim passenden Formularfeld.
 */
function personio_tool_unrequire(array &$elements, string $field_id, array &$hits): void {
    foreach ($elements as &$el) {
        if (($el['widgetType'] ?? '') === 'form' && !empty($el['settings']['form_fields'])) {
            $form_name = $el['settings']['form_name'] ?? '(ohne Namen)';
            foreach ($el['settings']['form_fields'] as &$field) {
                if (($field['custom_id'] ?? '') === $field_id && !empty($field['required'])) {
                    $field['required'] = '';
                    $hits[] = "Formular '$form_name', Feld '" . wp_strip_all_tags($field['field_label'] ?? $field_id) . "'";
                }
            }
            unset($field);
        }
        if (!empty($el['elements']) && is_array($el['elements'])) {
            personio_tool_unrequire($el['elements'], $field_id, $hits);
        }
    }
    unset($el);
}

global $wpdb;
$post_ids = $wpdb->get_col($wpdb->prepare(
    "SELECT pm.post_id FROM {$wpdb->postmeta} pm
     JOIN {$wpdb->posts} p ON p.ID = pm.post_id
     WHERE pm.meta_key = '_elementor_data'
       AND p.post_type <> 'revision'
       AND pm.meta_value LIKE %s",
    '%' . $wpdb->esc_like('"custom_id":"' . $field_id . '"') . '%'
));

$changed_posts = 0;
$changed_fields = 0;

foreach ($post_ids as $post_id) {
    $raw  = get_post_meta($post_id, '_elementor_data', true);
    $data = is_array($raw) ? $raw : json_decode((string) $raw, true);
    if (!is_array($data)) {
        echo "⚠️  #$post_id: _elementor_data nicht lesbar – übersprungen\n";
        continue;
    }

    $hits = [];
    personio_tool_unrequire($data, $field_id, $hits);
    if (empty($hits)) {
        continue;
    }

    $changed_posts++;
    $changed_fields += count($hits);
    printf("#%d [%s] %s\n", $post_id, get_post_type($post_id), get_the_title($post_id));
    foreach ($hits as $hit) {
        echo "     – $hit\n";
    }

    if ($apply) {
        update_post_meta($post_id, '_elementor_data_backup_unrequire', wp_slash($raw));
        update_post_meta($post_id, '_elementor_data', wp_slash(wp_json_encode($data)));
    }
}

echo "\n$changed_fields Feld(er) in $changed_posts Seite(n)/Template(s) " . ($apply ? 'geändert.' : 'würden geändert.') . "\n";

if ($apply && $changed_posts > 0 && class_exists('\Elementor\Plugin')) {
    \Elementor\Plugin::$instance->files_manager->clear_cache();
    echo "Elementor-Cache geleert.\n";
}
if (!$apply && $changed_posts > 0) {
    echo "Zum Speichern erneut mit '-- apply' aufrufen.\n";
}
