<?php

namespace EVN\Admin\Backups;

use DropboxAPI;
use EVN\Helpers\Encryption;
use MySql;

include_once __DIR__ . '/DropboxAPIClient/DropboxAPI.php';
include_once __DIR__ . '/SqlDump/MySql.php';
require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';

/**
 * Class AutoBackupMaster
 *
 * Handles site backups in sequential steps via WP-Cron to avoid server timeouts.
 * Each step is triggered as a separate cron event, and state is persisted
 * between steps using wp_options.
 *
 * Backup flow:
 *   Step 1 (initBackup)         - Create temp directory
 *   Step 2 (stepDumpDb)         - Write db_backup.sql.gz in time-limited parts (repeats)
 *   Step 3 (stepArchiveDb)      - Register db_backup.sql.gz in the archive list
 *   Step 4 (stepProcessQueue)   - For each item: upload the DB dump, or zip one chunk of
 *                                 wp-content/root files, upload it to Dropbox and delete it
 *                                 locally (repeats; several items per call within a time budget)
 *   Step 5                      - Upload metadata.json, report the Dropbox link
 *   Step 6 (stepCleanup)        - Delete temp directory and clear saved state
 *
 * Only one archive exists locally at a time, so a backup doesn't need free
 * disk space equal to the size of the site.
 */
class AutoBackupMaster {

    /** wp_options key used to persist backup state between cron steps */
    const STATE_OPTION = 'ev_backup_state';
    const LARGE_FILE_THRESHOLD = 20 * 1024 * 1024;   // 20 MB - chunked upload above this
    const CHUNK_SIZE_LIMIT     = 200 * 1024 * 1024;  // 200 MB per archive chunk
    const DB_FILENAME          = 'db_backup.sql.gz';
    /** Seconds of work per dump step; WP Engine kills requests after ~60 s */
    const DUMP_STEP_SECONDS    = 20;
    /** Seconds of work per archive/upload step; one item may run longer */
    const QUEUE_STEP_SECONDS   = 20;
    /** Upload attempts per file before it is skipped and reported as failed */
    const UPLOAD_ATTEMPTS      = 3;
    /** Legacy folder created by old versions on activation */
    const LEGACY_DIR           = 'backups';

    /** @var string Absolute path to the temporary backup directory */
    private $tmp_backup_dir;

    /** @var string Unique backup name, used for folder/archive naming */
    private $backup_name;

    /** @var array List of database archive filenames (e.g. ['db_backup.zip']) */
    private $db_parts = [];

    /** @var array List of site archive filenames (e.g. ['wp-content.zip', 'root_files.zip']) */
    private $file_parts = [];

    /** @var array|null Queue of folders and files for archiving */
    private $folders_queue = null;

    /** @var array|null Progress of the incremental DB dump */
    private $dump = null;

    /** @var string[] Files already uploaded to Dropbox */
    private $uploaded = [];

    /** @var string[] Files that could not be uploaded */
    private $failed = [];

    /** @var bool Dropbox folders for this backup are created */
    private $dropbox_ready = false;

    /**
     * Constructor — loads persisted state from wp_options.
     * On step 1 (initBackup) state will be empty; on steps 2-6 it will be populated.
     */
    public function __construct() {
        $this->loadState();
    }

    // -------------------------------------------------------------------------
    // State management
    // -------------------------------------------------------------------------

    private function loadState() {
        // Bypass object cache entirely - read directly from DB to avoid stale
        // values when running in a separate cron process on WP Engine
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                self::STATE_OPTION
            )
        );
        $state = $row ? maybe_unserialize($row->option_value) : [];
        if (!empty($state)) {
            $this->tmp_backup_dir = $state['tmp_backup_dir'] ?? '';
            $this->backup_name    = $state['backup_name']    ?? '';
            $this->db_parts       = $state['db_parts']       ?? [];
            $this->file_parts     = $state['file_parts']     ?? [];
            $this->folders_queue  = $state['folders_queue']  ?? null;
            $this->dump           = $state['dump']           ?? null;
            $this->uploaded       = $state['uploaded']       ?? [];
            $this->failed         = $state['failed']         ?? [];
            $this->dropbox_ready  = $state['dropbox_ready']  ?? false;
        }
    }

    private function saveState() {
        // Read started_at directly from DB (not cache) to preserve it across saves
        global $wpdb;
        $existing_row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                self::STATE_OPTION
            )
        );
        $existing    = $existing_row ? maybe_unserialize($existing_row->option_value) : [];
        $started_at  = $existing['started_at'] ?? time();

        $data = [
            'tmp_backup_dir' => $this->tmp_backup_dir,
            'backup_name'    => $this->backup_name,
            'db_parts'       => $this->db_parts,
            'file_parts'     => $this->file_parts,
            'folders_queue'  => $this->folders_queue,
            'dump'           => $this->dump,
            'uploaded'       => $this->uploaded,
            'failed'         => $this->failed,
            'dropbox_ready'  => $this->dropbox_ready,
            'started_at'     => $started_at,
        ];

        // Write directly to DB with autoload='no' to prevent WP Engine object cache
        // from serving a stale value to a concurrent cron process
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, %s, 'no')
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
                self::STATE_OPTION,
                maybe_serialize($data)
            )
        );
        wp_cache_delete(self::STATE_OPTION, 'options');
    }

    private function clearState() {
        delete_option(self::STATE_OPTION);
    }

    // -------------------------------------------------------------------------
    // Backup steps
    // -------------------------------------------------------------------------

    /**
     * Initializes the queue: collects all subfolders of wp-content
     * and adds a special 'wp-content-root' element for root files.
     * Called once after stepArchiveDb.
     */
    public function initFoldersQueue(): void {
        error_log("==== Everneu plugin log ====");
        error_log("==== AutoBackupMaster initFoldersQueue ====");

        $wp_content_src = WP_CONTENT_DIR;

        // The DB dump is uploaded first, then each archive is created and uploaded in turn
        $queue = [];
        foreach ($this->db_parts as $db_file) {
            $queue[] = ['type' => 'file', 'name' => $db_file];
        }

        $subdirs = glob($wp_content_src . '/*', GLOB_ONLYDIR) ?: [];
        foreach ($subdirs as $subdir) {
            $subdir_name = basename($subdir);

            $all_files = array_filter(
                $this->getFilesRecursive($subdir),
                fn($f) => strpos($f, $this->tmp_backup_dir) !== 0
            );

            if (empty($all_files)) {
                continue;
            }

            $chunks      = $this->splitFilesIntoChunks($all_files);
            $total_parts = count($chunks);

            foreach ($chunks as $i => $chunk_files) {
                $queue[] = [
                    'type'        => 'subdir-chunk',
                    'subdir'      => $subdir,
                    'subdir_name' => $subdir_name,
                    'files'       => $chunk_files,
                    'part'        => $i + 1,
                    'total_parts' => $total_parts,
                ];
            }
        }

        $queue[] = ['type' => 'wpcontent-root'];
        $queue[] = ['type' => 'site-root'];

        $this->folders_queue = $queue;
        $this->saveState();
        error_log('Backup initFoldersQueue: queue initialized with ' . count($queue) . ' items');
        error_log("==== End Everneu plugin log ====");
    }

    /**
     * Splits a list of file paths into chunks respecting both a size limit
     * and a dynamic file-count limit.
     *
     * The file-count limit is adaptive: directories with many small files
     * (plugins, themes — mostly PHP < 100 KB average) get a higher per-chunk
     * file limit (3000) so they don't explode into dozens of tiny archives.
     * Directories with large files (uploads - images/video) get a tighter
     * limit (500) to keep each cron step well within execution time limits.
     */
    private function splitFilesIntoChunks(array $files): array {
        $chunks        = [];
        $current_chunk = [];
        $current_size  = 0;

        $total_size = array_sum(array_map(fn($f) => @filesize($f) ?: 0, $files));
        $avg_size   = count($files) > 0 ? $total_size / count($files) : 0;
        $file_limit = $avg_size < 100 * 1024 ? 3000 : 500;

        foreach ($files as $f) {
            $fsize = @filesize($f) ?: 0;

            $would_exceed_size  = !empty($current_chunk) && ($current_size + $fsize > self::CHUNK_SIZE_LIMIT);
            $would_exceed_count = count($current_chunk) >= $file_limit;

            if ($would_exceed_size || $would_exceed_count) {
                $chunks[]      = $current_chunk;
                $current_chunk = [];
                $current_size  = 0;
            }

            $current_chunk[] = $f;
            $current_size   += $fsize;
        }

        if (!empty($current_chunk)) {
            $chunks[] = $current_chunk;
        }

        return $chunks;
    }

    /**
     * Step 4: works through the queue within a time budget.
     *
     * Each item goes through two phases, saved in the state, so a request
     * killed by the host never loses more than the current phase:
     *   1. archive - zip one chunk (skipped for ready files like the DB dump)
     *   2. upload  - send it to Dropbox and delete it locally
     *
     * Returns 'continue', 'done' or 'error'.
     */
    public function stepProcessQueue(): string {
        error_log("==== Everneu plugin log ====");
        error_log("==== AutoBackupMaster stepProcessQueue ====");

        if (empty($this->tmp_backup_dir) || $this->folders_queue === null) {
            error_log("Backup stepProcessQueue: no state or queue found");
            error_log("==== End Everneu plugin log ====");
            return 'error';
        }

        $dropbox = $this->connectDropbox();
        if (!$dropbox) {
            error_log("==== End Everneu plugin log ====");
            return 'error';
        }
        [$drops, $access_token] = $dropbox;

        $deadline = microtime(true) + self::QUEUE_STEP_SECONDS;

        // At least one phase per call, then continue while there is time left
        do {
            if (empty($this->folders_queue)) {
                break;
            }

            $item = &$this->folders_queue[0];

            // Phase 1: archive
            if (!isset($item['zip'])) {
                $item['zip'] = $this->archiveItem($item);   // filename or '' if nothing to archive
                $this->saveState();

                if ($item['zip'] === '') {
                    unset($item);
                    array_shift($this->folders_queue);
                    $this->saveState();
                    continue;
                }

                if (microtime(true) >= $deadline) {
                    unset($item);
                    break;
                }
            }

            // Phase 2: upload, then delete the local copy
            $result = $this->uploadFile($drops, $access_token, $item['zip']);

            if ($result === 'retry') {
                $item['attempts'] = ($item['attempts'] ?? 0) + 1;
                if ($item['attempts'] < self::UPLOAD_ATTEMPTS) {
                    error_log("Backup: upload of {$item['zip']} failed, attempt {$item['attempts']}, will retry");
                    unset($item);
                    $this->saveState();
                    break;
                }
                error_log("Backup: upload of {$item['zip']} failed " . self::UPLOAD_ATTEMPTS . " times, skipping");
                $this->failed[] = $item['zip'];
            }

            @unlink($this->tmp_backup_dir . '/' . $item['zip']);
            unset($item);
            array_shift($this->folders_queue);
            $this->saveState();

        } while (microtime(true) < $deadline);

        if (!empty($this->folders_queue)) {
            error_log('Backup stepProcessQueue: ' . count($this->folders_queue) . ' items left, '
                . count($this->uploaded) . ' files uploaded');
            error_log("==== End Everneu plugin log ====");
            return 'continue';
        }

        // Step 5: metadata and report
        $this->writeMetadata();
        $this->uploadFile($drops, $access_token, 'metadata.json');
        $this->reportDropboxLink($drops, $access_token);

        if (!empty($this->failed)) {
            error_log('Backup: finished with failed uploads - ' . implode(', ', $this->failed));
        }

        error_log('Backup step 5 done: ' . count($this->uploaded) . ' files uploaded');
        error_log("==== End Everneu plugin log ====");
        return 'done';
    }

    /**
     * Creates the archive for a queue item. Returns its filename,
     * or '' if there is nothing to archive.
     */
    private function archiveItem(array $item): string {
        switch ($item['type']) {
            case 'file':
                return is_file($this->tmp_backup_dir . '/' . $item['name']) ? $item['name'] : '';
            case 'subdir-chunk':
                return $this->archiveSubdirChunk($item);
            case 'wpcontent-root':
                return $this->archiveWpContentRootFiles();
            case 'site-root':
                return $this->archiveSiteRootFiles();
        }
        return '';
    }

    /**
     * Zips ONE pre-computed chunk of files from a wp-content subdirectory.
     */
    private function archiveSubdirChunk(array $item): string {
        $subdir      = $item['subdir'];
        $subdir_name = $item['subdir_name'];

        $zip_filename = $item['total_parts'] > 1
            ? 'wp-content_' . $subdir_name . '_part' . $item['part'] . '.zip'
            : 'wp-content_' . $subdir_name . '.zip';

        $files_to_add = [];
        foreach ($item['files'] as $f) {
            if (!file_exists($f)) continue;
            $files_to_add[] = [
                PCLZIP_ATT_FILE_NAME          => $f,
                PCLZIP_ATT_FILE_NEW_FULL_NAME => 'wp-content/' . $subdir_name . '/' . substr($f, strlen($subdir) + 1),
            ];
        }

        if (empty($files_to_add)) {
            error_log("Backup: chunk $zip_filename had no existing files, skipping");
            return '';
        }

        $path = $this->tmp_backup_dir . '/' . $zip_filename;
        @unlink($path);   // leftover of a killed request

        $archive = new \PclZip($path);
        if (!$archive->create($files_to_add)) {
            error_log("Backup: failed chunk $zip_filename - " . $archive->errorInfo(true));
            $this->failed[] = $zip_filename;
            return '';
        }

        $this->file_parts[] = $zip_filename;
        error_log("Backup: archived chunk $zip_filename (" . count($files_to_add) . " files)");
        return $zip_filename;
    }

    /**
     * Zips wp-content root files (not folders, not .sql).
     */
    private function archiveWpContentRootFiles(): string {
        $root_files = array_filter(glob(WP_CONTENT_DIR . '/*') ?: [], function ($f) {
            return is_file($f) && pathinfo($f, PATHINFO_EXTENSION) !== 'sql';
        });

        if (empty($root_files)) return '';

        $files_to_add = [];
        foreach ($root_files as $f) {
            $files_to_add[] = [
                PCLZIP_ATT_FILE_NAME          => $f,
                PCLZIP_ATT_FILE_NEW_FULL_NAME => 'wp-content/' . basename($f),
            ];
        }

        $path = $this->tmp_backup_dir . '/wp-content_root.zip';
        @unlink($path);

        $archive = new \PclZip($path);
        if (!$archive->create($files_to_add)) {
            error_log("Backup: failed wp-content_root.zip - " . $archive->errorInfo(true));
            $this->failed[] = 'wp-content_root.zip';
            return '';
        }

        $this->file_parts[] = 'wp-content_root.zip';
        error_log("Backup: archived wp-content root files");
        return 'wp-content_root.zip';
    }

    /**
     * Zips the root files of the site (not wp-content, not service files).
     */
    private function archiveSiteRootFiles(): string {
        $site_root = rtrim(ABSPATH, '/\\');

        $root_files = array_filter(glob($site_root . '/*') ?: [], function ($f) {
            return is_file($f) && !in_array(pathinfo($f, PATHINFO_EXTENSION), ['sql', 'log'], true);
        });

        if (empty($root_files)) return '';

        $zip = new \ZipArchive();
        if ($zip->open($this->tmp_backup_dir . '/root_files.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            error_log("Backup: failed root_files.zip");
            $this->failed[] = 'root_files.zip';
            return '';
        }
        foreach ($root_files as $f) {
            $zip->addFile($f, basename($f));
        }
        $zip->close();

        $this->file_parts[] = 'root_files.zip';
        error_log("Backup: archived site root files");
        return 'root_files.zip';
    }

    /**
     * Writes metadata.json with the final archive list.
     */
    private function writeMetadata(): void {
        error_log("==== Everneu plugin log ====");
        error_log("==== AutoBackupMaster writeMetadata ====");

        file_put_contents(
            $this->tmp_backup_dir . '/metadata.json',
            json_encode([
                'db'         => $this->db_parts,
                'files'      => $this->file_parts,
                'failed'     => $this->failed,
                'wp_version' => get_bloginfo('version'),
                'created_at' => date('Y-m-d H:i:s'),
            ], JSON_PRETTY_PRINT)
        );
        $this->saveState();

        error_log("Backup: metadata.json written");
        error_log("==== End Everneu plugin log ====");
    }


    /**
     * Step 1: Initialize backup.
     *
     * Removes leftover temp dirs from previous failed backups,
     * creates a unique temporary directory in wp-content/uploads.
     */
    public function initBackup(): bool {
        error_log("==== Everneu plugin log ====");
        error_log("==== AutoBackupMaster initBackup ====");

        $site_name = self::getSiteHost();
        $site_slug = str_replace(['.', ' ', ':'], ['_', '_', '-'], $site_name);

        self::removeLegacyDir();

        $active_state = get_option(self::STATE_OPTION, []);
        $active_dir   = $active_state['tmp_backup_dir'] ?? '';
        $started_at   = $active_state['started_at'] ?? 0;

        $is_stale = $started_at && (time() - $started_at > 6 * HOUR_IN_SECONDS);

        if (!empty($active_dir) && is_dir($active_dir) && !$is_stale) {
            error_log("Backup initBackup: another backup is in progress, aborting - $active_dir");
            error_log("==== End Everneu plugin log ====");
            return false;
        }

        if ($is_stale) {
            error_log("Backup initBackup: previous backup stuck for too long, force-cleaning - $active_dir");
            $this->deleteDir($active_dir);
            $this->clearState();
        }

        foreach (glob(wp_upload_dir()['basedir'] . '/' . $site_slug . '*') ?: [] as $old_dir) {
            if (is_dir($old_dir) && $old_dir !== $active_dir) {
                $this->deleteDir($old_dir);
                error_log("Backup initBackup: removed old temp dir - $old_dir");
            }
        }

        $this->backup_name = $site_name . date('_Y-m-d_H-i-s');

        // The temp dir is inside uploads and reachable over HTTP, so its name
        // gets a random part: the dump inside must not be guessable by URL.
        $this->tmp_backup_dir = wp_upload_dir()['basedir'] . '/'
            . str_replace(['.', ' ', ':'], ['_', '_', '-'], $this->backup_name)
            . '_' . wp_generate_password(24, false, false);
        $this->dump = null;

        // Use 0777 to ensure cron-triggered PHP processes (which may run under
        // a different system user than the web request) can write to this dir.
        if (!mkdir($this->tmp_backup_dir, 0777, true) && !is_dir($this->tmp_backup_dir)) {
            error_log("Backup initBackup: failed to create temp dir: {$this->tmp_backup_dir}");
            error_log("==== End Everneu plugin log ====");
            return false;
        }

        // Prevent directory listing
        @file_put_contents($this->tmp_backup_dir . '/index.php', "<?php\n// Silence is golden.\n");

        $this->saveState();
        error_log("Backup step 1 done: tmp dir created at {$this->tmp_backup_dir}");
        error_log("==== End Everneu plugin log ====");
        return true;
    }

    /**
     * Step 2: Write the SQL dump into db_backup.sql.gz, one time-limited part per call.
     * Returns 'continue', 'done' or 'error'.
     */
    public function stepDumpDb(): string {
        error_log("==== Everneu plugin log ====");
        error_log("==== AutoBackupMaster stepDumpDb ====");

        if (empty($this->tmp_backup_dir)) {
            error_log("Backup stepDumpDb: no state found");
            error_log("==== End Everneu plugin log ====");
            return 'error';
        }

        // On distributed filesystems (e.g. WP Engine NAS) the directory created
        // in step 1 may not yet be visible on the node handling this cron request.
        $attempts = 0;
        while (!is_dir($this->tmp_backup_dir) && $attempts < 5) {
            sleep(1);
            $attempts++;
            error_log("Backup stepDumpDb: waiting for tmp dir, attempt $attempts - {$this->tmp_backup_dir}");
        }

        if (!is_dir($this->tmp_backup_dir) || !is_writable($this->tmp_backup_dir)) {
            error_log("Backup stepDumpDb: tmp dir missing or not writable - {$this->tmp_backup_dir}");
            error_log("==== End Everneu plugin log ====");
            return 'error';
        }

        $database = new MySql();
        $file     = $this->tmp_backup_dir . '/' . self::DB_FILENAME;

        if (empty($this->dump)) {
            @unlink($file);
            $this->dump = $database->init_state($file);

            if (empty($this->dump['tables'])) {
                error_log("Backup stepDumpDb: no tables found");
                error_log("==== End Everneu plugin log ====");
                return 'error';
            }
            error_log('Backup stepDumpDb: starting dump of ' . count($this->dump['tables']) . ' tables');
        }

        $this->dump = $database->dump_step($this->dump, microtime(true) + self::DUMP_STEP_SECONDS);

        if (!empty($database->errors)) {
            error_log('Backup stepDumpDb: dump failed - ' . implode('; ', $database->errors));
            $this->saveState();
            error_log("==== End Everneu plugin log ====");
            return 'error';
        }

        $this->saveState();

        $progress = $this->dump['table_index'] . '/' . count($this->dump['tables']) . ' tables, '
            . $this->dump['rows'] . ' rows, ' . size_format((int) @filesize($file), 1);

        if ($this->dump['done']) {
            error_log("Backup step 2 done: dump complete ($progress)");
            error_log("==== End Everneu plugin log ====");
            return 'done';
        }

        error_log("Backup stepDumpDb: in progress ($progress)");
        error_log("==== End Everneu plugin log ====");
        return 'continue';
    }

    /**
     * Step 3: The dump is already compressed - just register it for upload.
     */
    public function stepArchiveDb(): bool {
        error_log("==== Everneu plugin log ====");
        error_log("==== AutoBackupMaster stepArchiveDb ====");

        $file = $this->tmp_backup_dir . '/' . self::DB_FILENAME;

        if (empty($this->tmp_backup_dir) || empty($this->dump['done']) || !is_file($file) || filesize($file) === 0) {
            error_log("Backup stepArchiveDb: dump file missing or incomplete - $file");
            error_log("==== End Everneu plugin log ====");
            return false;
        }

        if (!in_array(self::DB_FILENAME, $this->db_parts, true)) {
            $this->db_parts[] = self::DB_FILENAME;
        }

        $this->saveState();
        error_log("Backup step 3 done: " . self::DB_FILENAME . " ready (" . size_format(filesize($file), 1) . ")");
        error_log("==== End Everneu plugin log ====");
        return true;
    }

    /**
     * Gets a Dropbox access token and, once per backup, creates the folders.
     * Returns [DropboxAPI, access_token] or null.
     */
    private function connectDropbox(): ?array {
        $dropbox_settings = get_option('ev_dropbox_settings');
        if (is_string($dropbox_settings)) {
            $dropbox_settings = json_decode($dropbox_settings, true);
        }

        if (empty($dropbox_settings['refresh_token'])) {
            error_log("Backup: Dropbox settings not configured");
            return null;
        }

        $drops = new DropboxAPI(
            Encryption::decrypt($dropbox_settings['app_key']),
            Encryption::decrypt($dropbox_settings['app_secret']),
            Encryption::decrypt($dropbox_settings['access_code'])
        );
        $access_token = $drops->curlRefreshToken(Encryption::decrypt($dropbox_settings['refresh_token']));

        if (!$access_token) {
            error_log("Backup: failed to get Dropbox access token");
            return null;
        }

        if (!$this->dropbox_ready) {
            $site_name = self::getSiteHost();
            if (!$drops->GetListFolder($access_token, $site_name)) {
                $drops->CreateFolder($access_token, $site_name);
            }
            $drops->CreateFolder($access_token, $site_name . '/' . $this->backup_name);
            $this->dropbox_ready = true;
            $this->saveState();
        }

        return [$drops, $access_token];
    }

    /**
     * Uploads one file from the temp dir. Returns 'ok', 'missing' or 'retry'.
     */
    private function uploadFile(DropboxAPI $drops, string $access_token, string $name): string {
        $local_path = $this->tmp_backup_dir . '/' . $name;

        if (!is_file($local_path)) {
            error_log("Backup uploadFile: file not found, skipping - $local_path");
            return 'missing';
        }

        $size = filesize($local_path);
        $fp   = fopen($local_path, 'rb');
        if (!$fp || $size === false) {
            error_log("Backup uploadFile: cannot open - $local_path");
            return 'retry';
        }

        $remote = self::getSiteHost() . '/' . $this->backup_name . '/' . $name;

        try {
            $response = $size > self::LARGE_FILE_THRESHOLD
                ? $drops->SendLargeFile($access_token, $remote, $fp, $size)
                : $drops->SendFile($access_token, $remote, $fp, $size);
        } catch (\Throwable $e) {
            error_log("Backup uploadFile: error on $name - " . $e->getMessage());
            $response = false;
        } finally {
            if (is_resource($fp)) fclose($fp);
        }

        $decoded = is_string($response) ? json_decode($response, true) : null;
        if (empty($decoded['id']) && empty($decoded['name'])) {
            error_log("Backup uploadFile: upload not confirmed for $name - response: " . var_export($response, true));
            return 'retry';
        }

        $this->uploaded[] = $name;
        error_log("Backup uploadFile: uploaded $name (" . size_format($size, 1) . ")");
        return 'ok';
    }

    /**
     * Sends the Dropbox folder link to the backups report (Google Sheets).
     */
    private function reportDropboxLink(DropboxAPI $drops, string $access_token): void {
        $linkData = $drops->getOrCreateSharedLinkForFolder($access_token, '/Secondary Backups/' . self::getSiteHost());

        if ($linkData === false) {
            error_log("Backup: Dropbox link failed, report not sent");
            return;
        }

        if (\EVN\Cron\BackupCronHandler::isTestRun()) {
            // Test backups must not appear in the production backups report
            error_log("Backup: test mode, report (sendtoGoogleUrls) skipped");
            return;
        }

        $sitemap_file = EVN_DIR . 'includes/class/Admin/Settings/SiteMap/SiteMap.php';
        if (file_exists($sitemap_file)) {
            require_once $sitemap_file;
        }

        if (function_exists('sendtoGoogleUrls')) {
            sendtoGoogleUrls(get_home_url(), $linkData);
            error_log("Backup: sendtoGoogleUrls called successfully");
        } else {
            error_log("Backup: sendtoGoogleUrls not found - $sitemap_file");
        }
    }

    /**
     * Step 6: Clean up temporary files.
     */
    public function stepCleanup(): void {
        error_log("==== Everneu plugin log ====");
        error_log("==== AutoBackupMaster stepCleanup ====");

        if (!empty($this->tmp_backup_dir)) {
            $this->deleteDir($this->tmp_backup_dir);
            error_log("Backup step 6 done: temp directory deleted - {$this->tmp_backup_dir}");
        }

        $this->clearState();
        error_log("Backup step 6 done: state cleared");
        error_log("==== End Everneu plugin log ====");
    }

    // -------------------------------------------------------------------------
    // Helper methods
    // -------------------------------------------------------------------------

    /**
     * Host used for the Dropbox folder and temp dir names.
     * Same value as before (HTTP_HOST), with a fallback for WP-CLI.
     */
    public static function getSiteHost(): string {
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($host === '') {
            $host = (string) parse_url(home_url(), PHP_URL_HOST);
        }
        return strtolower($host);
    }

    /**
     * Removes the empty uploads/backups folder created by old plugin versions.
     * A non-empty folder is left alone and reported in the log.
     */
    public static function removeLegacyDir(): void {
        $dir = wp_upload_dir(null, false)['basedir'] . '/' . self::LEGACY_DIR;
        if (!is_dir($dir)) {
            return;
        }

        $contents = array_diff(scandir($dir) ?: [], ['.', '..']);
        if (empty($contents)) {
            @rmdir($dir);
            error_log("Backup: removed empty legacy dir - $dir");
        } else {
            error_log("Backup: legacy dir is not empty, left as is - $dir (" . count($contents) . " items)");
        }
    }

    /**
     * Recursively collect all files in a directory.
     * Skips .sql, .zip, .log and .gz files.
     */
    private function getFilesRecursive(string $dir): array {
        $rii   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        $files = [];

        $excludeExtensions = ['sql', 'zip', 'log', 'gz'];

        foreach ($rii as $file) {
            if (!$file->isFile()) continue;
            $ext = pathinfo($file->getFilename(), PATHINFO_EXTENSION);
            if (in_array($ext, $excludeExtensions, true)) continue;
            $files[] = $file->getRealPath();
        }

        return $files;
    }

    /**
     * Recursively delete a directory and all its contents.
     */
    private function deleteDir(string $dirPath) {
        if (!is_dir($dirPath)) return;

        $files = array_diff(scandir($dirPath), ['.', '..']);

        foreach ($files as $file) {
            $fullPath = $dirPath . DIRECTORY_SEPARATOR . $file;
            is_dir($fullPath) ? $this->deleteDir($fullPath) : @unlink($fullPath);
        }

        @rmdir($dirPath);
    }
}
