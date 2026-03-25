<?php
/**
 * Plugin Name:     Ledger Staking Import Plugin
 * Plugin URI:      https://www.ledger.com
 * Description:     Import staking page content updates from a CSV file.
 * Author:          Ledger
 * Author URI:      https://www.ledger.com
 * Text Domain:     ledger-staking-import-plugin
 * Domain Path:     /languages
 * Version:         0.1.0
 *
 * @package         Ledger_Staking_Import_Plugin
 */

add_action('admin_menu', 'init_si_admin_menu');

/**
 * Register the staking import submenu.
 *
 * @return void
 */
function init_si_admin_menu() {
	add_submenu_page(
		'edit.php?post_type=staking',
		__('Import', 'ledger-v2'),
		__('Import', 'ledger-v2'),
		'manage_options',
		'staking-import',
		'init_si_admin_menu_callback'
	);
}

/**
 * Render the staking importer screen.
 *
 * @return void
 */
function init_si_admin_menu_callback() {
	$messages = _si_handle_upload();
	?>
	<div class="wrap">
		<h1><?php esc_html_e('Staking Importer', 'ledger-v2'); ?></h1>
		<h2><?php esc_html_e('Upload a File', 'ledger-v2'); ?></h2>
		<?php _si_render_messages($messages); ?>
		<p>
			<?php esc_html_e('This importer updates existing staking pages using the CSV slug column. Empty cells are ignored. Use __EMPTY__ to clear a supported field.', 'ledger-v2'); ?>
		</p>

		<form method="post" enctype="multipart/form-data">
			<?php wp_nonce_field('staking_import_upload', 'staking_import_nonce'); ?>
			<input type="file" id="upload_csv" name="upload_csv" accept=".csv" />
			<?php submit_button('Upload'); ?>
		</form>
	</div>
	<?php
}

/**
 * Render importer messages.
 *
 * @param array $messages The messages to render.
 * @return void
 */
function _si_render_messages($messages) {
	if (empty($messages)) {
		return;
	}

	foreach ($messages as $message) {
		$type = !empty($message['type']) ? $message['type'] : 'info';
		$text = !empty($message['text']) ? $message['text'] : '';

		$notice_class = 'notice notice-info inline';
		if ($type === 'success') {
			$notice_class = 'notice notice-success inline';
		} elseif ($type === 'warning') {
			$notice_class = 'notice notice-warning inline';
		} elseif ($type === 'error') {
			$notice_class = 'notice notice-error inline';
		}
		?>
		<div class="<?php echo esc_attr($notice_class); ?>">
			<p><?php echo esc_html($text); ?></p>
		</div>
		<?php
	}
}

/**
 * Handle the uploaded CSV file.
 *
 * @return array
 */
function _si_handle_upload() {
	$messages = array();

	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_FILES['upload_csv'])) {
		return $messages;
	}

	if (!current_user_can('manage_options')) {
		$messages[] = array(
			'type' => 'error',
			'text' => __('You are not allowed to import staking data.', 'ledger-v2'),
		);

		return $messages;
	}

	if (!function_exists('update_field')) {
		$messages[] = array(
			'type' => 'error',
			'text' => __('ACF is required to run the staking importer.', 'ledger-v2'),
		);

		return $messages;
	}

	$nonce = !empty($_POST['staking_import_nonce']) ? sanitize_text_field(wp_unslash($_POST['staking_import_nonce'])) : '';
	if (empty($nonce) || !wp_verify_nonce($nonce, 'staking_import_upload')) {
		$messages[] = array(
			'type' => 'error',
			'text' => __('Security check failed. Please try again.', 'ledger-v2'),
		);

		return $messages;
	}

	$file_id = media_handle_upload('upload_csv', 0);
	if (is_wp_error($file_id)) {
		$messages[] = array(
			'type' => 'error',
			'text' => sprintf(
				/* translators: %s: upload error message */
				__('Error uploading file: %s', 'ledger-v2'),
				$file_id->get_error_message()
			),
		);

		return $messages;
	}

	$messages[] = array(
		'type' => 'success',
		'text' => __('File upload successful.', 'ledger-v2'),
	);

	return array_merge($messages, _si_process_csv($file_id));
}

/**
 * Parse the CSV and update staking pages.
 *
 * @param int $file_id The uploaded attachment ID.
 * @return array
 */
function _si_process_csv($file_id) {
	$file_path = get_attached_file($file_id);

	if (empty($file_path) || !file_exists($file_path)) {
		return array(
			array(
				'type' => 'error',
				'text' => __('Uploaded file could not be found.', 'ledger-v2'),
			),
		);
	}

	$file_obj = new SplFileObject($file_path);
	$file_obj->setFlags(
		SplFileObject::READ_CSV
		| SplFileObject::SKIP_EMPTY
		| SplFileObject::READ_AHEAD
		| SplFileObject::DROP_NEW_LINE
	);
	$file_obj->setCsvControl(',');

	$messages = array();
	$headers = array();
	$summary = array(
		'updated' => 0,
		'skipped' => 0,
		'errors' => 0,
	);
	$line_number = 0;

	foreach ($file_obj as $csv_data) {
		$line_number++;

		if (!is_array($csv_data) || _si_is_csv_row_empty($csv_data)) {
			continue;
		}

		if (empty($headers)) {
			$headers = _si_normalize_csv_headers($csv_data);

			if (!in_array('slug', $headers, true)) {
				return array(
					array(
						'type' => 'error',
						'text' => __('Missing required "slug" column in CSV headers.', 'ledger-v2'),
					),
				);
			}

			continue;
		}

		$row = _si_map_csv_row($headers, $csv_data);
		$result = _si_update_staking_post_from_row($row);

		if ($result['status'] === 'updated') {
			$summary['updated']++;
		} elseif ($result['status'] === 'error') {
			$summary['errors']++;
		} else {
			$summary['skipped']++;
		}

		$messages[] = array(
			'type' => $result['type'],
			'text' => sprintf(
				/* translators: 1: CSV line number, 2: line result */
				__('Line %1$d: %2$s', 'ledger-v2'),
				$line_number,
				$result['message']
			),
		);
	}

	array_unshift(
		$messages,
		array(
			'type' => 'info',
			'text' => sprintf(
				/* translators: 1: updated count, 2: skipped count, 3: error count */
				__('Import summary: %1$d updated, %2$d skipped, %3$d errors.', 'ledger-v2'),
				$summary['updated'],
				$summary['skipped'],
				$summary['errors']
			),
		)
	);

	return $messages;
}

/**
 * Update one staking post from an associative CSV row.
 *
 * @param array $row The CSV row keyed by normalized header.
 * @return array
 */
function _si_update_staking_post_from_row($row) {
	$has_slug_column = false;
	$slug_value = _si_get_first_available_row_value($row, array('slug'), $has_slug_column);
	$slug = sanitize_title($slug_value);

	if (!$has_slug_column || empty($slug)) {
		return array(
			'status' => 'skipped',
			'type' => 'warning',
			'message' => __('Missing slug value, row skipped.', 'ledger-v2'),
		);
	}

	$post_id = _si_get_staking_post_id_by_slug($slug);
	if (empty($post_id)) {
		return array(
			'status' => 'skipped',
			'type' => 'warning',
			'message' => sprintf(
				/* translators: %s: staking page slug */
				__('No staking page found for slug "%s".', 'ledger-v2'),
				$slug
			),
		);
	}

	$has_updates = false;
	$has_title_column = false;
	$post_title = _si_get_first_available_row_value($row, array('post_title'), $has_title_column);

	if ($has_title_column && $post_title !== '' && !_si_is_clear_value($post_title)) {
		$post_status = get_post_status($post_id);
		$post_result = wp_update_post(
			array(
				'ID' => $post_id,
				'post_status' => $post_status,
				'post_title' => sanitize_text_field($post_title),
			),
			true
		);

		if (is_wp_error($post_result)) {
			return array(
				'status' => 'error',
				'type' => 'error',
				'message' => sprintf(
					/* translators: 1: staking page slug, 2: WordPress error */
					__('Unable to update "%1$s": %2$s', 'ledger-v2'),
					$slug,
					$post_result->get_error_message()
				),
			);
		}

		$has_updates = true;
	}

	$has_updates = _si_update_post_meta_from_row($post_id, $row, array('seo_title', '_yoast_wpseo_title'), '_yoast_wpseo_title', 'text') || $has_updates;
	$has_updates = _si_update_post_meta_from_row($post_id, $row, array('seo_description', '_yoast_wpseo_metadesc'), '_yoast_wpseo_metadesc', 'text') || $has_updates;

	$has_updates = _si_update_field_from_row($post_id, $row, array('general_cover_title'), 'general_cover_title', 'text') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('general_cover_text'), 'general_cover_text', 'content') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('general_cover_link_url'), 'general_cover_link_url', 'url') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('general_cover_link_label'), 'general_cover_link_label', 'text') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('general_cover_asterisk'), 'general_cover_asterisk', 'content') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('general_cover_illustration'), 'general_cover_illustration', 'image') || $has_updates;

	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_category_benefits_title'), 'staking_category_benefits_title', 'text') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_category_benefits_text'), 'staking_category_benefits_text', 'content') || $has_updates;
	$has_updates = _si_update_repeater_from_row(
		$post_id,
		$row,
		'staking_category_benefits_items',
		'/^benefit_(\d+)_(icon|title|text)$/',
		array('icon', 'title', 'text'),
		array(
			'icon' => 'icon',
			'title' => 'text',
			'text' => 'content',
		)
	) || $has_updates;

	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_category_why_title'), 'staking_category_why_title', 'text') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_category_why_link'), 'staking_category_why_link', 'url') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_category_why_label_link'), 'staking_category_why_label_link', 'text') || $has_updates;
	$has_updates = _si_update_repeater_from_row(
		$post_id,
		$row,
		'staking_category_why_items',
		'/^why_(\d+)_(icon|title|text)$/',
		array('icon', 'title', 'text'),
		array(
			'icon' => 'icon',
			'title' => 'text',
			'text' => 'content',
		)
	) || $has_updates;

	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_category_rewards_title'), 'staking_category_rewards_title', 'text') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_category_rewards_text'), 'staking_category_rewards_text', 'content') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_category_rewards_button_label'), 'staking_category_rewards_button_label', 'text') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_category_rewards_button_url'), 'staking_category_rewards_button_url', 'url') || $has_updates;

	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_category_carousel_title'), 'staking_category_carousel_title', 'text') || $has_updates;
	$has_updates = _si_update_repeater_from_row(
		$post_id,
		$row,
		'staking_category_carousel_items',
		'/^step_(\d+)_(title|text|link_label|link_url|link_label_2|link_url_2)$/',
		array('title', 'text', 'link_label', 'link_url', 'link_label_2', 'link_url_2'),
		array(
			'title' => 'text',
			'text' => 'content',
			'link_label' => 'text',
			'link_url' => 'url',
			'link_label_2' => 'text',
			'link_url_2' => 'url',
		)
	) || $has_updates;

	$has_updates = _si_update_repeater_from_row(
		$post_id,
		$row,
		'general_faq_items',
		'/^faq_(\d+)_(question|answer)$/',
		array('question', 'answer'),
		array(
			'question' => 'text',
			'answer' => 'faq_answer',
		)
	) || $has_updates;

	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_crypto_name'), 'staking_crypto_name', 'text') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('staking_crypto_symbol'), 'staking_crypto_symbol', 'text') || $has_updates;
	$has_updates = _si_update_field_from_row($post_id, $row, array('validator_node'), 'validator_node', 'bool') || $has_updates;

	if (!$has_updates) {
		return array(
			'status' => 'skipped',
			'type' => 'warning',
			'message' => sprintf(
				/* translators: %s: staking page slug */
				__('No updatable values provided for "%s".', 'ledger-v2'),
				$slug
			),
		);
	}

	return array(
		'status' => 'updated',
		'type' => 'success',
		'message' => sprintf(
			/* translators: %s: staking page slug */
			__('Updated staking page "%s".', 'ledger-v2'),
			$slug
		),
	);
}

/**
 * Get a staking post ID from its slug.
 *
 * @param string $slug The staking page slug.
 * @return int
 */
function _si_get_staking_post_id_by_slug($slug) {
	$post_ids = get_posts(
		array(
			'name' => $slug,
			'post_type' => 'staking',
			'post_status' => array('publish', 'draft', 'pending', 'future', 'private'),
			'posts_per_page' => 1,
			'fields' => 'ids',
		)
	);

	if (empty($post_ids)) {
		return 0;
	}

	$post_id = (int) $post_ids[0];
	$default_language_post_id = apply_filters('wpml_object_id', $post_id, 'staking', false, 'en');

	return !empty($default_language_post_id) ? (int) $default_language_post_id : $post_id;
}

/**
 * Update one ACF field from CSV aliases.
 *
 * @param int    $post_id     The post ID.
 * @param array  $row         The CSV row.
 * @param array  $csv_keys    Accepted CSV keys.
 * @param string $field_name  The ACF field name.
 * @param string $field_type  The field type.
 * @return bool
 */
function _si_update_field_from_row($post_id, $row, $csv_keys, $field_name, $field_type = 'content') {
	$has_key = false;
	$value = _si_get_first_available_row_value($row, $csv_keys, $has_key);

	if (!$has_key || $value === '') {
		return false;
	}

	if (_si_is_clear_value($value)) {
		update_field($field_name, _si_get_empty_value($field_type), $post_id);

		return true;
	}

	update_field($field_name, _si_prepare_value($value, $field_type), $post_id);

	return true;
}

/**
 * Update one post meta value from CSV aliases.
 *
 * @param int    $post_id    The post ID.
 * @param array  $row        The CSV row.
 * @param array  $csv_keys   Accepted CSV keys.
 * @param string $meta_key   The post meta key.
 * @param string $value_type The expected value type.
 * @return bool
 */
function _si_update_post_meta_from_row($post_id, $row, $csv_keys, $meta_key, $value_type = 'text') {
	$has_key = false;
	$value = _si_get_first_available_row_value($row, $csv_keys, $has_key);

	if (!$has_key || $value === '') {
		return false;
	}

	if (_si_is_clear_value($value)) {
		delete_post_meta($post_id, $meta_key);

		return true;
	}

	update_post_meta($post_id, $meta_key, _si_prepare_value($value, $value_type));

	return true;
}

/**
 * Update a repeater field from numbered CSV columns.
 *
 * @param int    $post_id            The post ID.
 * @param array  $row                The CSV row.
 * @param string $field_name         The repeater field name.
 * @param string $pattern            The CSV header regex.
 * @param array  $sub_fields         Ordered repeater sub-fields.
 * @param array  $sub_field_types    The repeater sub-field types.
 * @return bool
 */
function _si_update_repeater_from_row($post_id, $row, $field_name, $pattern, $sub_fields, $sub_field_types) {
	if (_si_should_clear_repeater($row, $field_name)) {
		update_field($field_name, array(), $post_id);

		return true;
	}

	$rows_by_index = array();
	$has_matching_columns = false;

	foreach ($row as $key => $value) {
		if (!preg_match($pattern, $key, $matches)) {
			continue;
		}

		$has_matching_columns = true;

		if ($value === '' || _si_is_clear_value($value)) {
			continue;
		}

		$index = (int) $matches[1];
		$sub_field = $matches[2];
		$rows_by_index[$index][$sub_field] = _si_prepare_value(
			$value,
			!empty($sub_field_types[$sub_field]) ? $sub_field_types[$sub_field] : 'content'
		);
	}

	if (!$has_matching_columns) {
		return false;
	}

	if (empty($rows_by_index)) {
		return false;
	}

	ksort($rows_by_index);
	$repeater_items = array();

	foreach ($rows_by_index as $row_values) {
		$item = array();
		foreach ($sub_fields as $sub_field) {
			$item[$sub_field] = array_key_exists($sub_field, $row_values) ? $row_values[$sub_field] : '';
		}

		if (!_si_is_repeater_item_empty($item)) {
			$repeater_items[] = $item;
		}
	}

	if (empty($repeater_items)) {
		return false;
	}

	update_field($field_name, $repeater_items, $post_id);

	return true;
}

/**
 * Check whether the repeater should be cleared explicitly.
 *
 * @param array  $row        The CSV row.
 * @param string $field_name The repeater field name.
 * @return bool
 */
function _si_should_clear_repeater($row, $field_name) {
	$has_field_key = false;
	$field_value = _si_get_first_available_row_value($row, array($field_name), $has_field_key);
	if ($has_field_key && _si_is_clear_value($field_value)) {
		return true;
	}

	$clear_key = 'clear_' . $field_name;
	$has_clear_key = false;
	$clear_value = _si_get_first_available_row_value($row, array($clear_key), $has_clear_key);

	return $has_clear_key && _si_normalize_bool($clear_value);
}

/**
 * Get the first available value from a CSV row.
 *
 * @param array $row        The CSV row.
 * @param array $keys       Accepted aliases.
 * @param bool  $has_key    Whether one of the keys exists.
 * @return string
 */
function _si_get_first_available_row_value($row, $keys, &$has_key = false) {
	$has_key = false;

	foreach ($keys as $key) {
		$normalized_key = _si_normalize_csv_header($key);
		if (!array_key_exists($normalized_key, $row)) {
			continue;
		}

		$has_key = true;

		return $row[$normalized_key];
	}

	return '';
}

/**
 * Normalize a CSV header.
 *
 * @param string $header The CSV header.
 * @return string
 */
function _si_normalize_csv_header($header) {
	$header = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header);
	$header = strtolower(trim($header));
	$header = preg_replace('/[\s\-]+/', '_', $header);
	$header = preg_replace('/[^a-z0-9_]/', '', $header);

	return $header;
}

/**
 * Normalize CSV headers.
 *
 * @param array $headers The raw CSV headers.
 * @return array
 */
function _si_normalize_csv_headers($headers) {
	$normalized_headers = array();

	foreach ($headers as $header) {
		$normalized_headers[] = _si_normalize_csv_header($header);
	}

	return $normalized_headers;
}

/**
 * Map a CSV row using normalized headers.
 *
 * @param array $headers  The CSV headers.
 * @param array $csv_data The CSV row.
 * @return array
 */
function _si_map_csv_row($headers, $csv_data) {
	$row = array();

	foreach ($headers as $index => $header) {
		if ($header === '') {
			continue;
		}

		$row[$header] = _si_normalize_csv_value(isset($csv_data[$index]) ? $csv_data[$index] : '');
	}

	return $row;
}

/**
 * Normalize one CSV value.
 *
 * @param mixed $value The raw CSV value.
 * @return string
 */
function _si_normalize_csv_value($value) {
	if (!is_scalar($value)) {
		return '';
	}

	return trim((string) $value);
}

/**
 * Check whether a CSV row is empty.
 *
 * @param array $row The raw CSV row.
 * @return bool
 */
function _si_is_csv_row_empty($row) {
	foreach ($row as $value) {
		if (_si_normalize_csv_value($value) !== '') {
			return false;
		}
	}

	return true;
}

/**
 * Check whether a value is an explicit clear token.
 *
 * @param string $value The CSV value.
 * @return bool
 */
function _si_is_clear_value($value) {
	return strtoupper(trim((string) $value)) === '__EMPTY__';
}

/**
 * Normalize boolean-like CSV values.
 *
 * @param mixed $value The CSV value.
 * @return bool
 */
function _si_normalize_bool($value) {
	$value = strtolower(trim((string) $value));

	return in_array($value, array('1', 'true', 'yes', 'y', 'on'), true);
}

/**
 * Prepare one CSV value based on its field type.
 *
 * @param string $value      The CSV value.
 * @param string $value_type The field type.
 * @return mixed
 */
function _si_prepare_value($value, $value_type) {
	if ($value_type === 'text') {
		return sanitize_text_field($value);
	}

	if ($value_type === 'url') {
		return esc_url_raw($value);
	}

	if ($value_type === 'bool') {
		return _si_normalize_bool($value);
	}

	if ($value_type === 'image') {
		if (is_numeric($value)) {
			return absint($value);
		}

		if (filter_var($value, FILTER_VALIDATE_URL)) {
			return esc_url_raw($value);
		}

		return sanitize_text_field($value);
	}

	if ($value_type === 'icon') {
		return wp_kses_post($value);
	}

	if ($value_type === 'faq_answer') {
		return wp_kses_post(_si_hyphen_to_html_list($value));
	}

	return wp_kses_post($value);
}

/**
 * Get the empty value for a field type.
 *
 * @param string $value_type The field type.
 * @return mixed
 */
function _si_get_empty_value($value_type) {
	if ($value_type === 'bool') {
		return false;
	}

	return '';
}

/**
 * Check whether a repeater item is empty.
 *
 * @param array $item The repeater item.
 * @return bool
 */
function _si_is_repeater_item_empty($item) {
	foreach ($item as $value) {
		if (is_bool($value)) {
			if ($value) {
				return false;
			}
			continue;
		}

		if ($value !== '' && $value !== null) {
			return false;
		}
	}

	return true;
}

/**
 * Convert hyphenated and numbered lines into HTML lists.
 *
 * @param string $text The original text.
 * @return string
 */
function _si_hyphen_to_html_list($text) {
	$matches = array();
	preg_match_all("/[0-9|-].? (.*)/", $text, $matches);

	if (!empty($matches[0]) && !empty($matches[1])) {
		$is_number = false;
		foreach ($matches[0] as $key => $match) {
			if ($match[0] !== '-') {
				$is_number = true;
			}

			$text = str_replace($match, 'str_text_' . $key, $text);
		}

		foreach ($matches[1] as $key => $match) {
			$text = str_replace(
				'str_text_' . $key,
				($key === 0 ? ($is_number ? '<ol>' : '<ul>') : '') .
				'<li>' . $match . '</li>' .
				($key === (count($matches[1]) - 1) ? ($is_number ? '</ol>' : '</ul>') : ''),
				$text
			);
		}
	}

	return $text;
}
