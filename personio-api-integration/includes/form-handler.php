<?php
add_action('elementor_pro/forms/new_record', function($record, $handler) {
    $form_name = $record->get_form_settings('form_name');
    personio_log("[PersonioAPI] Formular '$form_name' wurde abgesendet.");

    $token = get_personio_access_token();
    $job_map = personio_api_fetch_and_store_jobs();
    
    $post_response = personio_post_application($record);


}, 10, 2);
