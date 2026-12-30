<?php

/**
 * Incremental MySQL dump into a single gzip file.
 *
 * The dump is produced in several short steps (each limited by a time budget),
 * because WP Engine terminates web requests (including wp-cron) after ~60 s.
 * Progress is kept in a state array that the caller persists between steps.
 *
 * Every step appends a new gzip member to the same .sql.gz file. A file made of
 * concatenated gzip members is a valid gzip file: gunzip, zcat and phpMyAdmin
 * read it as one stream.
 *
 * String values are exported via MySQL HEX(), so PHP never touches the raw
 * bytes and serialized data (Beaver Builder, ACF, etc.) can't be corrupted.
 * Large tables are read with a cursor on the integer primary key
 * (WHERE pk > last ORDER BY pk), so speed doesn't degrade on big tables
 * the way LIMIT offset does.
 */
class MySql
{
    /** Rows per SELECT / INSERT statement */
    const ROWS_PER_BATCH = 200;

    public $errors = [];

    /** @var resource|null gz file handle for the current step */
    private $gz = null;

    /**
     * Creates the initial dump state.
     *
     * @param string $file Absolute path of the .sql.gz file
     */
    public function init_state(string $file): array {
        return [
            'file'           => $file,
            'tables'         => $this->get_tables(),
            'table_index'    => 0,
            'table_started'  => false,
            'pk'             => null,   // integer primary key column, or null for OFFSET mode
            'last_pk'        => null,
            'offset'         => 0,
            'header_written' => false,
            'done'           => false,
            'rows'           => 0,
        ];
    }

    /**
     * Runs one dump step until the deadline. Returns the updated state.
     * Check $state['done'] and $this->errors after the call.
     */
    public function dump_step(array $state, float $deadline): array {
        $this->gz = @gzopen($state['file'], 'ab6');
        if (!$this->gz) {
            $this->error('Could not open the dump file for writing: ' . $state['file']);
            return $state;
        }

        if (!$state['header_written']) {
            $this->write_header();
            $state['header_written'] = true;
        }

        // At least one batch per step, even if the deadline has already passed
        while ($state['table_index'] < count($state['tables'])) {
            $table = $state['tables'][$state['table_index']];

            if (!$state['table_started']) {
                $state['pk']            = $this->get_int_primary_key($table);
                $state['last_pk']       = null;
                $state['offset']        = 0;
                $state['table_started'] = true;

                if (!$this->write_structure($table)) {
                    // Table vanished or can't be read: skip it, keep the rest of the dump
                    $state = $this->next_table($state, $table);
                    continue;
                }
            }

            $finished = $this->dump_rows($table, $state, $deadline);

            if (!empty($this->errors)) {
                break;
            }

            if ($finished) {
                $state = $this->next_table($state, $table);
            }

            if (microtime(true) >= $deadline) {
                break;
            }
        }

        if (empty($this->errors) && $state['table_index'] >= count($state['tables'])) {
            $this->write("\nSET FOREIGN_KEY_CHECKS=1;\n");
            $state['done'] = true;
        }

        gzclose($this->gz);
        $this->gz = null;

        return $state;
    }

    /**
     * Dumps batches of rows until the table is finished or the deadline is hit.
     * Returns true when the table is finished.
     */
    private function dump_rows(string $table, array &$state, float $deadline): bool {
        global $wpdb;

        [$select_sql, $col_types] = $this->get_select($table);
        if ($select_sql === null) {
            $this->error("Error getting columns of $table");
            return true;
        }

        $q_table = $this->backquote($table);

        do {
            if ($state['pk'] !== null) {
                $q_pk  = $this->backquote($state['pk']);
                $where = $state['last_pk'] !== null ? 'WHERE ' . $q_pk . ' > ' . (int) $state['last_pk'] : '';
                $sql   = "SELECT {$select_sql} FROM {$q_table} {$where} ORDER BY {$q_pk} LIMIT " . self::ROWS_PER_BATCH;
            } else {
                $sql = "SELECT {$select_sql} FROM {$q_table} LIMIT " . (int) $state['offset'] . ', ' . self::ROWS_PER_BATCH;
            }

            $rows = $wpdb->get_results($sql, ARRAY_A);

            if ($wpdb->last_error) {
                $this->error("Error reading $table: " . $wpdb->last_error);
                return true;
            }

            if (empty($rows)) {
                return true;
            }

            $groups = [];
            foreach ($rows as $row) {
                $values = [];
                foreach ($row as $key => $raw) {
                    if ($raw === null) {
                        $values[] = 'NULL';
                    } elseif ($col_types[$key] === 'int') {
                        $values[] = $raw === '' ? 'NULL' : (string) $raw;
                    } elseif ($raw === '') {
                        $values[] = "''";
                    } else {
                        $values[] = '0x' . $raw;
                    }
                }
                $groups[] = '(' . implode(', ', $values) . ')';
            }

            $this->write('INSERT INTO ' . $q_table . " VALUES\n" . implode(",\n", $groups) . ";\n");

            $count = count($rows);
            $state['rows'] += $count;

            if ($state['pk'] !== null) {
                $state['last_pk'] = $rows[$count - 1][$state['pk']];
            } else {
                $state['offset'] += $count;
            }

            if ($count < self::ROWS_PER_BATCH) {
                return true;
            }
        } while (microtime(true) < $deadline);

        return false;
    }

    private function next_table(array $state, string $table): array {
        $this->write("\n# End of data contents of table " . $this->backquote($table) . "\n");
        $this->write("# --------------------------------------------------------\n\n");

        $state['table_index']++;
        $state['table_started'] = false;
        $state['pk']            = null;
        $state['last_pk']       = null;
        $state['offset']        = 0;

        return $state;
    }

    private function write_header(): void {
        $this->write("# WordPress MySQL database backup\n");
        $this->write("#\n");
        $this->write('# Generated: ' . gmdate('l j. F Y H:i') . " UTC\n");
        $this->write('# Database: ' . $this->backquote(DB_NAME) . "\n");
        $this->write("# --------------------------------------------------------\n\n");
        // Keep rows with id = 0 as they are instead of assigning a new auto-increment value
        $this->write("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
        // Tables with FOREIGN KEY constraints can be created in any order
        $this->write("SET FOREIGN_KEY_CHECKS=0;\n\n");
    }

    private function write_structure(string $table): bool {
        global $wpdb;

        $create = $wpdb->get_row('SHOW CREATE TABLE ' . $this->backquote($table), ARRAY_N);
        if (empty($create[1])) {
            $this->write("#\n# Skipped table $table: SHOW CREATE TABLE failed\n#\n");
            error_log("MySql: SHOW CREATE TABLE failed for $table, skipping");
            return false;
        }

        $this->write("# --------------------------------------------------------\n");
        $this->write('# Table: ' . $this->backquote($table) . "\n");
        $this->write("# --------------------------------------------------------\n\n");
        $this->write('DROP TABLE IF EXISTS ' . $this->backquote($table) . ";\n");
        $this->write($create[1] . ";\n\n");

        return true;
    }

    /**
     * SELECT list (integers as is, everything else as HEX) and column type map.
     */
    private function get_select(string $table): array {
        global $wpdb;

        $columns = $wpdb->get_results('SHOW COLUMNS FROM ' . $this->backquote($table), ARRAY_A);
        if (!$columns) {
            return [null, []];
        }

        $types = [];
        $parts = [];
        foreach ($columns as $col) {
            $name   = $col['Field'];
            $is_int = $this->is_int_type($col['Type']);

            $types[$name] = $is_int ? 'int' : 'str';
            $parts[]      = $is_int
                ? $this->backquote($name)
                : 'HEX(' . $this->backquote($name) . ') AS ' . $this->backquote($name);
        }

        return [implode(', ', $parts), $types];
    }

    /**
     * Returns the primary key column if the key is a single integer column, otherwise null.
     */
    private function get_int_primary_key(string $table): ?string {
        global $wpdb;

        $keys = $wpdb->get_results('SHOW KEYS FROM ' . $this->backquote($table) . " WHERE Key_name = 'PRIMARY'", ARRAY_A);
        if (!$keys || count($keys) !== 1) {
            return null;
        }

        $column = $keys[0]['Column_name'];
        $info   = $wpdb->get_row(
            $wpdb->prepare('SHOW COLUMNS FROM ' . $this->backquote($table) . ' LIKE %s', $column),
            ARRAY_A
        );

        return ($info && $this->is_int_type($info['Type'])) ? $column : null;
    }

    private function is_int_type(string $type): bool {
        return (bool) preg_match('/^(tiny|small|medium|big)?int\b/i', $type);
    }

    /**
     * Base tables only: views can't be restored with INSERT.
     */
    public function get_tables(): array {
        global $wpdb;

        $rows = $wpdb->get_results("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'", ARRAY_N);
        return array_map(fn($r) => $r[0], $rows ?: []);
    }

    private function write(string $data): void {
        if ($this->gz && !@gzwrite($this->gz, $data)) {
            $this->error('Error writing to the dump file');
        }
    }

    public function backquote(string $name): string {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function error(string $msg): void {
        $this->errors[] = $msg;
    }
}
