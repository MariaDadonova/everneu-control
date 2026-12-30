<?php

namespace EVN\Cron;

use EVN\Helpers\Environment;
use EVN\Admin\Backups\AutoBackupMaster;

class BackupCronHandler {

    /**
     * Single-event steps of the backup chain.
     * They are stored in the database, so they can be copied
     * from production to another environment mid-backup.
     */
    public const STEP_HOOKS = [
        'backup_step_dump_db',
        'backup_step_archive_db',
        'backup_step_archive_folder',
        'backup_step_upload_dropbox',
        'backup_step_cleanup',
    ];

    public function __construct() {
        add_action('schedule_backup_by_month',    [$this, 'run']);
        add_action('backup_step_dump_db',         [$this, 'step_dump_db']);
        add_action('backup_step_archive_db',      [$this, 'step_archive_db']);
        add_action('backup_step_archive_folder',  [$this, 'step_archive_folder']);
        add_action('backup_step_upload_dropbox',  [$this, 'step_upload_dropbox']);
        add_action('backup_step_cleanup',         [$this, 'step_cleanup']);

        if (is_admin() && self::isTestMode()) {
            add_action('admin_notices', [$this, 'test_mode_notice']);
        }
    }

    /**
     * Reminds that the test constant is set, so it isn't forgotten in wp-config.php.
     */
    public function test_mode_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (Environment::isConfirmedProduction()) {
            $text = 'This is a production environment, so the constant has no effect here. Remove it from wp-config.php.';
        } else {
            $text = 'Backups can run on this environment and are uploaded to Dropbox; the backups report is not updated. '
                . 'Emails stay blocked. Remove the constant from wp-config.php after testing.';
        }

        echo '<div class="notice notice-error"><p><strong>Everneu Control:</strong> '
            . '<code>EVERNEU_BACKUP_TEST_MODE</code> is enabled in wp-config.php. '
            . esc_html($text) . '</p></div>';
    }

    /**
     * Every step checks the environment, not only run():
     * steps copied from production must not continue on another environment
     * and upload to the production Dropbox.
     */
    private function isAllowed(string $step): bool {
        if (Environment::isConfirmedProduction()) {
            return true;
        }

        if (self::isTestMode()) {
            error_log('EVN Backup: ' . $step . ' running in test mode on ' . Environment::getCurrentHost());
            return true;
        }

        error_log('EVN Backup: ' . $step . ' skipped, non-production environment ('
            . Environment::detect() . ', ' . Environment::getCurrentHost() . ')');

        self::clearSteps();

        return false;
    }

    /**
     * Allows running a backup on a non-production environment for testing,
     * without treating the environment as production (emails stay blocked).
     * Add to wp-config.php of a dev/staging site only for the time of the test:
     *   define('EVERNEU_BACKUP_TEST_MODE', true);
     */
    public static function isTestMode(): bool {
        return defined('EVERNEU_BACKUP_TEST_MODE') && EVERNEU_BACKUP_TEST_MODE;
    }

    /**
     * True when a backup runs only because of the test constant (not on confirmed production).
     */
    public static function isTestRun(): bool {
        return self::isTestMode() && !Environment::isConfirmedProduction();
    }

    public static function clearSteps(): void {
        foreach (self::STEP_HOOKS as $hook) {
            wp_clear_scheduled_hook($hook);
        }
    }

    public function run() {
        if (!$this->isAllowed(__FUNCTION__)) {
            return;
        }

        require_once EVN_DIR . 'includes/class/Admin/Backups/AutoBackupMaster.php';
        $backup = new AutoBackupMaster();
        if ($backup->initBackup()) {
            wp_clear_scheduled_hook('backup_step_dump_db');
            wp_schedule_single_event(time() + 5, 'backup_step_dump_db');
            spawn_cron();
            error_log('Backup initiated successfully.');
        } else {
            error_log('Failed to initiate backup.');
        }
    }

    public function step_dump_db() {
        if (!$this->isAllowed(__FUNCTION__)) {
            return;
        }

        error_log('Backup step_dump_db CALLED');
        require_once EVN_DIR . 'includes/class/Admin/Backups/AutoBackupMaster.php';
        $backup = new AutoBackupMaster();
        $result = $backup->stepDumpDb();

        if ($result === 'continue') {
            // The dump is written in parts - run the next part
            $this->scheduleStep('backup_step_dump_db');
        } elseif ($result === 'done') {
            wp_clear_scheduled_hook('backup_step_dump_db');
            $this->scheduleStep('backup_step_archive_db');
        } else {
            error_log('Backup step_dump_db FAILED — scheduling cleanup');
            $this->scheduleStep('backup_step_cleanup');
        }
    }

    private function scheduleStep(string $hook): void {
        wp_clear_scheduled_hook($hook);
        wp_schedule_single_event(time() + 5, $hook);
        spawn_cron();
    }

    public function step_archive_db() {
        if (!$this->isAllowed(__FUNCTION__)) {
            return;
        }

        error_log('Backup step_archive_db CALLED');
        require_once EVN_DIR . 'includes/class/Admin/Backups/AutoBackupMaster.php';
        $backup = new AutoBackupMaster();
        if ($backup->stepArchiveDb()) {
            $backup->initFoldersQueue();
            wp_clear_scheduled_hook('backup_step_archive_folder');
            wp_schedule_single_event(time() + 5, 'backup_step_archive_folder');
            spawn_cron();
        } else {
            error_log('Backup step_archive_db FAILED — scheduling cleanup');
            wp_schedule_single_event(time() + 5, 'backup_step_cleanup');
            spawn_cron();
        }
    }

    /**
     * Archives, uploads and deletes queue items one by one (several per call).
     */
    public function step_archive_folder() {
        if (!$this->isAllowed(__FUNCTION__)) {
            return;
        }

        error_log('Backup step_archive_folder CALLED');
        require_once EVN_DIR . 'includes/class/Admin/Backups/AutoBackupMaster.php';
        $backup = new AutoBackupMaster();
        $result = $backup->stepProcessQueue();

        if ($result === 'continue') {
            $this->scheduleStep('backup_step_archive_folder');
        } elseif ($result === 'done') {
            wp_clear_scheduled_hook('backup_step_archive_folder');
            $this->scheduleStep('backup_step_cleanup');
        } else {
            error_log('Backup step_archive_folder FAILED — scheduling cleanup');
            $this->scheduleStep('backup_step_cleanup');
        }
    }

    /**
     * Kept for backups started before the update: uploading is now part of
     * step_archive_folder, so continue from there.
     */
    public function step_upload_dropbox() {
        $this->step_archive_folder();
    }

    public function step_cleanup() {
        require_once EVN_DIR . 'includes/class/Admin/Backups/AutoBackupMaster.php';
        $backup = new AutoBackupMaster();
        $backup->stepCleanup();
        error_log('Backup cleanup done.');
    }

}