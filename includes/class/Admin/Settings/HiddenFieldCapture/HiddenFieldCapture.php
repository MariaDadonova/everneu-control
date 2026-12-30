<?php

namespace EVN\Admin\Settings\HiddenFieldCapture;

/**
 *
 *  Hidden Field Capture for Gravity Forms
 *
 *  Problem: hidden fields with {embed_url} and {referer} are filled by PHP when
 *  the page is rendered. With full-page caching (WP Engine, Pantheon) the cached
 *  HTML keeps the values of the visitor who triggered the cache, so other
 *  visitors submit someone else's URL, UTM parameters and click ids.
 *
 *  Solution:
 *  - PHP marks these fields with a class (evn-hfc-embed_url / evn-hfc-referer)
 *    and renders them EMPTY, so no visitor data ends up in the cache.
 *  - JS (assets/js/hidden-field-capture.js) fills them in the browser:
 *    {embed_url} from window.location.href, {referer} from document.referrer.
 *    An empty referrer stays empty instead of keeping a stale value.
 *
 *  Fields are detected in two ways:
 *  - default value exactly {embed_url} or {referer};
 *  - legacy setup (Kazbek's snippet): "Allow field to be populated dynamically"
 *    with Parameter Name ev-gf-embed-url or ev-gf-referer.
 *
 *  Settings (option ev_hidden_field_capture):
 *  - enabled:        site-wide on/off, on by default
 *  - disabled_forms: ids of forms where capture is off. Storing the disabled
 *                    list means new forms are active by default.
 *
 */

class HiddenFieldCapture
{
    const OPTION = 'ev_hidden_field_capture';

    // Merge tag => class added to the field container
    const TAGS = [
        'embed_url' => 'evn-hfc-embed_url',
        'referer'   => 'evn-hfc-referer',
    ];

    // Legacy Parameter Names (dynamic population) => merge tag they stand for
    const PARAM_NAMES = [
        'ev-gf-embed-url' => 'embed_url',
        'ev-gf-referer'   => 'referer',
    ];

    const NONCE = 'evn_hfc_save';

    public function __construct() {
        add_filter('gform_pre_render', [$this, 'prepare_form'], 20);
    }


    /* ---------------------------------------------------------------------
     * Settings
     * ------------------------------------------------------------------ */

    public static function get_settings(): array {
        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? $saved : [];

        return [
            'enabled'        => array_key_exists('enabled', $saved) ? (bool) $saved['enabled'] : true,
            'disabled_forms' => array_map('intval', (array) ($saved['disabled_forms'] ?? [])),
        ];
    }

    public static function is_form_enabled(int $form_id): bool {
        $settings = self::get_settings();
        return $settings['enabled'] && !in_array($form_id, $settings['disabled_forms'], true);
    }


    /* ---------------------------------------------------------------------
     * Frontend
     * ------------------------------------------------------------------ */

    /**
     * Gravity Forms gform_pre_render: marks {embed_url}/{referer} hidden fields
     * and clears their server-side value. Only affects rendering: on submit,
     * Gravity Forms uses the values posted by the browser.
     */
    public function prepare_form($form) {
        // Don't touch the form editor, entries and other admin screens
        if (is_admin() && !wp_doing_ajax()) {
            return $form;
        }

        if (!is_array($form) || empty($form['id']) || empty($form['fields'])) {
            return $form;
        }

        if (!self::is_form_enabled((int) $form['id'])) {
            return $form;
        }

        $found = false;

        foreach ($form['fields'] as $field) {
            $tag = self::get_capture_tag($field);
            if (!$tag) {
                continue;
            }

            $class = self::TAGS[$tag];
            $field->cssClass = trim(($field->cssClass ?? '') . ' ' . $class);
            $field->defaultValue = '';
            $found = true;
        }

        if ($found) {
            $this->enqueue_script();
        }

        return $form;
    }

    /**
     * Returns 'embed_url' or 'referer' if the field is a hidden field whose
     * default value is exactly that merge tag, otherwise null.
     */
    public static function get_capture_tag($field): ?string {
        if (!is_object($field) || ($field->type ?? '') !== 'hidden') {
            return null;
        }

        $default = trim((string) ($field->defaultValue ?? ''));

        foreach (array_keys(self::TAGS) as $tag) {
            if ($default === '{' . $tag . '}') {
                return $tag;
            }
        }

        // Legacy setup: detected by the dynamic population Parameter Name
        $param = trim((string) ($field->inputName ?? ''));
        if ($param !== '' && isset(self::PARAM_NAMES[$param])) {
            return self::PARAM_NAMES[$param];
        }

        return null;
    }

    private function enqueue_script(): void {
        $path = EVN_DIR . 'assets/js/hidden-field-capture.js';

        wp_enqueue_script(
            'evn-hidden-field-capture',
            EVN_URL . 'assets/js/hidden-field-capture.js',
            ['jquery'],
            file_exists($path) ? filemtime($path) : null,
            true
        );
    }


    /* ---------------------------------------------------------------------
     * Admin UI (Settings → Forms → Hidden Field Capture)
     * ------------------------------------------------------------------ */

    public static function display_ui(): void {
        echo '<h3 style="margin-top: 40px; margin-bottom: 10px;">Hidden Field Capture</h3>';
        echo '<p style="max-width: 900px;">Hidden fields with <code>{embed_url}</code> and <code>{referer}</code> are filled in the visitor\'s browser instead of on the server, so page caching can\'t store one visitor\'s URL and UTM parameters for everyone else.</p>';

        if (!class_exists('GFAPI')) {
            echo '<span style="color: red">GravityForms plugin is not active.</span>';
            return;
        }

        if (isset($_POST['evn_hfc_submit'])) {
            self::save_settings();
        }

        $settings = self::get_settings();
        $forms    = \GFAPI::get_forms(null, false, 'id');
        $forms    = is_array($forms) ? $forms : [];

        $with_fields = 0;
        $active      = 0;
        foreach ($forms as $form) {
            if (self::get_form_capture_fields($form)) {
                $with_fields++;
                if (self::is_form_enabled((int) $form['id'])) {
                    $active++;
                }
            }
        }

        // Summary line, handy for the audit spreadsheet
        printf(
            '<p><strong>Summary:</strong> %d forms, %d with {embed_url}/{referer} hidden fields, capture active on %d.</p>',
            count($forms),
            $with_fields,
            $active
        );
        ?>

        <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=ec_settings')); ?>#hfc">
            <?php wp_nonce_field(self::NONCE); ?>

            <p>
                <label>
                    <input type="checkbox" name="evn_hfc_enabled" value="1" <?php checked($settings['enabled']); ?>>
                    <strong>Enable Hidden Field Capture on this site</strong>
                </label>
            </p>

            <table class="tg evn-hfc-table">
                <thead>
                <tr>
                    <th>ID</th>
                    <th>Form Name</th>
                    <th>Form Status</th>
                    <th>Capture fields</th>
                    <th>Status</th>
                    <th>Capture on this form</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($forms as $form) :
                    $form_id  = (int) $form['id'];
                    $fields   = self::get_form_capture_fields($form);
                    $enabled  = !in_array($form_id, $settings['disabled_forms'], true);

                    if (!$fields) {
                        $status = '<span style="color: #777">No capture fields</span>';
                    } elseif (!$settings['enabled']) {
                        $status = '<span style="color: red">Off (disabled site-wide)</span>';
                    } elseif ($enabled) {
                        $status = '<span style="color: green">Active</span>';
                    } else {
                        $status = '<span style="color: red">Off for this form</span>';
                    }
                    ?>
                    <tr>
                        <td><?php echo esc_html($form_id); ?></td>
                        <td><?php echo esc_html($form['title'] ?? ''); ?></td>
                        <td><?php echo !empty($form['is_active']) ? 'Active' : 'Not active'; ?></td>
                        <td>
                            <?php
                            if ($fields) {
                                foreach ($fields as $f) {
                                    echo esc_html($f['label']) . ' <code>{' . esc_html($f['tag']) . '}</code>';
                                    if ($f['legacy']) {
                                        echo ' <small title="Detected by Parameter Name (legacy setup)">(param ' . esc_html($f['param']) . ')</small>';
                                    }
                                    echo '<br>';
                                }
                            } else {
                                echo '&mdash;';
                            }
                            ?>
                        </td>
                        <td><?php echo $status; ?></td>
                        <td>
                            <input type="hidden" name="evn_hfc_forms[]" value="<?php echo esc_attr($form_id); ?>">
                            <input type="checkbox" name="evn_hfc_enabled_forms[]" value="<?php echo esc_attr($form_id); ?>" <?php checked($enabled); ?>>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <br>
            <input type="submit" name="evn_hfc_submit" class="button button-primary" value="Save">
        </form>
        <?php
    }

    /**
     * @return array<int, array{label: string, tag: string}>
     */
    public static function get_form_capture_fields(array $form): array {
        $result = [];

        foreach ($form['fields'] ?? [] as $field) {
            $tag = self::get_capture_tag($field);
            if ($tag) {
                $param = trim((string) ($field->inputName ?? ''));
                $result[] = [
                    'label'  => (string) ($field->label ?? ('Field ' . ($field->id ?? ''))),
                    'tag'    => $tag,
                    'legacy' => trim((string) ($field->defaultValue ?? '')) !== '{' . $tag . '}' && isset(self::PARAM_NAMES[$param]),
                    'param'  => $param,
                ];
            }
        }

        return $result;
    }

    private static function save_settings(): void {
        if (!current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>You do not have permission to change these settings.</p></div>';
            return;
        }

        check_admin_referer(self::NONCE);

        $listed  = array_map('intval', (array) ($_POST['evn_hfc_forms'] ?? []));
        $checked = array_map('intval', (array) ($_POST['evn_hfc_enabled_forms'] ?? []));

        // Keep previously disabled forms that weren't listed (e.g. deleted or not loaded)
        $previous = self::get_settings()['disabled_forms'];
        $disabled = array_diff($previous, $listed);

        foreach ($listed as $form_id) {
            if (!in_array($form_id, $checked, true)) {
                $disabled[] = $form_id;
            }
        }

        update_option(self::OPTION, [
            'enabled'        => !empty($_POST['evn_hfc_enabled']),
            'disabled_forms' => array_values(array_unique(array_map('intval', $disabled))),
        ]);

        echo '<div class="notice notice-success"><p>Hidden Field Capture settings saved.</p></div>';
    }
}
