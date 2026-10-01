<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace tool_s3logs;

use tool_s3logs\task\process_logs;

/**
 * Unit tests for process_logs task.
 *
 * @package    tool_s3logs
 * @category   test
 * @copyright  Catalyst IT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_s3logs\task\process_logs
 */
final class process_logs_test extends \advanced_testcase {
    /** @var int 18 months in seconds (plugin default max log age). */
    private const DEFAULT_INTERVAL = 60 * 60 * 24 * 30 * 18;

    /**
     * Invoke a private method on a fresh process_logs instance via reflection.
     *
     * @param string $method Method name.
     * @param array  $args   Arguments to pass.
     * @return mixed
     */
    private function invoke_private(string $method, array $args = []) {
        $task = new process_logs();
        $ref  = new \ReflectionMethod(process_logs::class, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($task, $args);
    }

    /**
     * Data provider for get_course_filter_sql tests.
     *
     * @return array
     */
    public static function get_course_filter_sql_provider(): array {
        return [
            'empty courseids' => ['', 'include', '', []],
            'whitespace-only courseids' => ['   ', 'include', '', []],
            'only one comma provided' => [',', 'include', '', []],
            'include mode with multiple IDs' => ['0,42', 'include', ' AND courseid IN (?,?)', [0, 42]],
            'exclude mode with multiple IDs' => ['0,1', 'exclude', ' AND courseid NOT IN (?,?)', [0, 1]],
            'non-numeric tokens' => ['abc,foo,bar', 'include', '', []],
            'double commas produce no empty tokens' => ['42,,107', 'include', ' AND courseid IN (?,?)', [42, 107]],
            'trailing comma produces no phantom zero' => ['42,', 'include', ' AND courseid = ?', [42]],
        ];
    }

    /**
     * Various tests for the courseids and the coursefiltermode settings.
     *
     * @param string $courseids          The courseids setting value to test.
     * @param string $coursefiltermode   The coursefiltermode setting value to test.
     * @param string $expectedsql        The expected SQL snippet returned by get_course_filter
     * @param array  $expectedparams     The expected params array returned by get_course_filter_sql.
     *
     * @dataProvider get_course_filter_sql_provider
     * @covers \tool_s3logs\task\process_logs::get_course_filter_sql
     */
    public function test_get_course_filter_sql($courseids, $coursefiltermode, $expectedsql, $expectedparams): void {
        $config = (object)['courseids' => $courseids, 'coursefiltermode' => $coursefiltermode];
        [$sql, $params] = $this->invoke_private('get_course_filter_sql', [$config]);

        $this->assertSame($expectedsql, $sql);
        $this->assertSame($expectedparams, $params);
    }

    /**
     * With no course filter, all sufficiently old records are extracted.
     *
     * @covers \tool_s3logs\task\process_logs::extract_records
     */
    public function test_extract_records_returns_all_old_logs(): void {
        global $DB;
        $this->resetAfterTest();

        $ctx = \context_system::instance();
        $record = (object)[
            'edulevel'          => 0,
            'contextid'         => $ctx->id,
            'contextlevel'      => $ctx->contextlevel,
            'contextinstanceid' => $ctx->instanceid,
            'userid'            => 1,
            'timecreated'       => time() - self::DEFAULT_INTERVAL - 1,
        ];

        $record->courseid = 0;
        $id1 = $DB->insert_record('logstore_standard_log', $record);
        $record->courseid = 42;
        $id2 = $DB->insert_record('logstore_standard_log', $record);
        $record->courseid = 100;
        $id3 = $DB->insert_record('logstore_standard_log', $record);
        // Recent record — must not be extracted.
        $record->timecreated = time();
        $record->courseid = 0;
        $DB->insert_record('logstore_standard_log', $record);

        $this->assertEquals(4, $DB->count_records('logstore_standard_log'));

        $config   = (object)['courseids' => '', 'coursefiltermode' => 'include'];
        $tempdir  = make_temp_directory('s3logs_test');
        $tempfile = tempnam($tempdir, 's3logs_test_');
        $fp       = fopen($tempfile, 'w');

        $this->expectOutputRegex('/Getting records older than/');
        $ids = $this->invoke_private('extract_records', [time() + 3600, self::DEFAULT_INTERVAL, $fp, $config]);
        fclose($fp);

        $this->assertContains($id1, $ids);
        $this->assertContains($id2, $ids);
        $this->assertContains($id3, $ids);
        $this->assertCount(3, $ids);
    }

    /**
     * Records newer than the max-age threshold are never extracted.
     *
     * @covers \tool_s3logs\task\process_logs::extract_records
     */
    public function test_extract_records_excludes_recent_logs(): void {
        global $DB;
        $this->resetAfterTest();

        $ctx = \context_system::instance();
        $record = (object)[
            'edulevel'          => 0,
            'contextid'         => $ctx->id,
            'contextlevel'      => $ctx->contextlevel,
            'contextinstanceid' => $ctx->instanceid,
            'userid'            => 1,
            'timecreated'       => time(),
        ];
        $DB->insert_record('logstore_standard_log', $record);
        $record->timecreated = time() - 60;
        $DB->insert_record('logstore_standard_log', $record);

        $config   = (object)['courseids' => '', 'coursefiltermode' => 'include'];
        $tempdir  = make_temp_directory('s3logs_test');
        $tempfile = tempnam($tempdir, 's3logs_test_');
        $fp       = fopen($tempfile, 'w');

        $this->expectOutputRegex('/Getting records older than/');
        $ids = $this->invoke_private('extract_records', [time() + 3600, self::DEFAULT_INTERVAL, $fp, $config]);
        fclose($fp);

        $this->assertEmpty($ids);
    }

    /**
     * Include filter: only records matching the listed course IDs are extracted.
     * Primary use case: courseid = 0 targets logs outside any course context.
     *
     * @covers \tool_s3logs\task\process_logs::extract_records
     * @covers \tool_s3logs\task\process_logs::get_course_filter_sql
     */
    public function test_extract_records_include_filter_targets_courseid_zero(): void {
        global $DB;
        $this->resetAfterTest();

        $ctx = \context_system::instance();
        $record = (object)[
            'edulevel'          => 0,
            'contextid'         => $ctx->id,
            'contextlevel'      => $ctx->contextlevel,
            'contextinstanceid' => $ctx->instanceid,
            'userid'            => 1,
            'timecreated'       => time() - self::DEFAULT_INTERVAL - 1,
        ];

        $record->courseid = 0;
        $site = $DB->insert_record('logstore_standard_log', $record);
        $record->courseid = 42;
        $DB->insert_record('logstore_standard_log', $record);
        $record->courseid = 100;
        $DB->insert_record('logstore_standard_log', $record);

        $config   = (object)['courseids' => '0', 'coursefiltermode' => 'include'];
        $tempdir  = make_temp_directory('s3logs_test');
        $tempfile = tempnam($tempdir, 's3logs_test_');
        $fp       = fopen($tempfile, 'w');

        $this->expectOutputRegex('/Getting records older than/');
        $ids = $this->invoke_private('extract_records', [time() + 3600, self::DEFAULT_INTERVAL, $fp, $config]);
        fclose($fp);

        $this->assertContains($site, $ids);
        $this->assertCount(1, $ids);
    }

    /**
     * Include filter with multiple course IDs extracts all matching records.
     *
     * @covers \tool_s3logs\task\process_logs::extract_records
     * @covers \tool_s3logs\task\process_logs::get_course_filter_sql
     */
    public function test_extract_records_include_filter_multiple_courses(): void {
        global $DB;
        $this->resetAfterTest();

        $ctx = \context_system::instance();
        $record = (object)[
            'edulevel'          => 0,
            'contextid'         => $ctx->id,
            'contextlevel'      => $ctx->contextlevel,
            'contextinstanceid' => $ctx->instanceid,
            'userid'            => 1,
            'timecreated'       => time() - self::DEFAULT_INTERVAL - 1,
        ];

        $record->courseid = 0;
        $id0  = $DB->insert_record('logstore_standard_log', $record);
        $record->courseid = 42;
        $id42 = $DB->insert_record('logstore_standard_log', $record);
        $record->courseid = 100;
        $DB->insert_record('logstore_standard_log', $record);

        $config   = (object)['courseids' => '0,42', 'coursefiltermode' => 'include'];
        $tempdir  = make_temp_directory('s3logs_test');
        $tempfile = tempnam($tempdir, 's3logs_test_');
        $fp       = fopen($tempfile, 'w');

        $this->expectOutputRegex('/Getting records older than/');
        $ids = $this->invoke_private('extract_records', [time() + 3600, self::DEFAULT_INTERVAL, $fp, $config]);
        fclose($fp);

        $this->assertContains($id0, $ids);
        $this->assertContains($id42, $ids);
        $this->assertCount(2, $ids);
    }

    /**
     * Exclude filter: records matching the listed course IDs are skipped.
     *
     * @covers \tool_s3logs\task\process_logs::extract_records
     * @covers \tool_s3logs\task\process_logs::get_course_filter_sql
     */
    public function test_extract_records_exclude_course_filter(): void {
        global $DB;
        $this->resetAfterTest();

        $ctx = \context_system::instance();
        $record = (object)[
            'edulevel'          => 0,
            'contextid'         => $ctx->id,
            'contextlevel'      => $ctx->contextlevel,
            'contextinstanceid' => $ctx->instanceid,
            'userid'            => 1,
            'timecreated'       => time() - self::DEFAULT_INTERVAL - 1,
        ];

        $record->courseid = 0;
        $DB->insert_record('logstore_standard_log', $record);
        $record->courseid = 42;
        $id42  = $DB->insert_record('logstore_standard_log', $record);
        $record->courseid = 100;
        $id100 = $DB->insert_record('logstore_standard_log', $record);

        $config   = (object)['courseids' => '0', 'coursefiltermode' => 'exclude'];
        $tempdir  = make_temp_directory('s3logs_test');
        $tempfile = tempnam($tempdir, 's3logs_test_');
        $fp       = fopen($tempfile, 'w');

        $this->expectOutputRegex('/Getting records older than/');
        $ids = $this->invoke_private('extract_records', [time() + 3600, self::DEFAULT_INTERVAL, $fp, $config]);
        fclose($fp);

        $this->assertContains($id42, $ids);
        $this->assertContains($id100, $ids);
        $this->assertCount(2, $ids);
    }

    /**
     * All-non-numeric courseids drops the filter — all old records are returned.
     *
     * @covers \tool_s3logs\task\process_logs::extract_records
     * @covers \tool_s3logs\task\process_logs::get_course_filter_sql
     */
    public function test_extract_records_non_numeric_courseids_returns_all(): void {
        global $DB;
        $this->resetAfterTest();

        $ctx = \context_system::instance();
        $record = (object)[
            'edulevel'          => 0,
            'contextid'         => $ctx->id,
            'contextlevel'      => $ctx->contextlevel,
            'contextinstanceid' => $ctx->instanceid,
            'userid'            => 1,
            'timecreated'       => time() - self::DEFAULT_INTERVAL - 1,
        ];

        $record->courseid = 0;
        $id1 = $DB->insert_record('logstore_standard_log', $record);
        $record->courseid = 42;
        $id2 = $DB->insert_record('logstore_standard_log', $record);

        $config   = (object)['courseids' => 'abc,xyz', 'coursefiltermode' => 'include'];
        $tempdir  = make_temp_directory('s3logs_test');
        $tempfile = tempnam($tempdir, 's3logs_test_');
        $fp       = fopen($tempfile, 'w');

        $this->expectOutputRegex('/Getting records older than/');
        $ids = $this->invoke_private('extract_records', [time() + 3600, self::DEFAULT_INTERVAL, $fp, $config]);
        fclose($fp);

        $this->assertContains($id1, $ids);
        $this->assertContains($id2, $ids);
        $this->assertCount(2, $ids);
    }

    // Prefix / keyname tests.

    /**
     * The S3 keyname is {prefix}_{date}_{first}_{last}.csv.gz, where {date} is the
     * earliest record's timecreated, not the time the task ran.
     *
     * @covers \tool_s3logs\task\process_logs::build_keyname
     */
    public function test_keyname_uses_configured_prefix(): void {
        $earliest = strtotime('2024-03-15 10:00:00');

        foreach (['myprefix', 'logs', 'archive'] as $prefix) {
            $keyname = $this->invoke_private('build_keyname', [$prefix, $earliest, 10, 20]);

            $this->assertSame(
                "{$prefix}_2024-03-15_10_20.csv.gz",
                $keyname,
                "Keyname '$keyname' does not match expected format for prefix '$prefix'"
            );
        }
    }

    // Memory guard tests.

    /**
     * has_memory_exceeded returns true when current usage is already above the 80% threshold.
     *
     * @covers \tool_s3logs\task\process_logs::has_memory_exceeded
     */
    public function test_has_memory_exceeded_returns_true_above_threshold(): void {
        $original = ini_get('memory_limit');
        // Set the limit to 120% of current usage so the 80% threshold falls below current usage.
        // Use try/finally to guarantee restoration even if an assertion fails.
        $result = ini_set('memory_limit', (string)(int)ceil(memory_get_usage(true) * 1.2));
        $this->assertNotFalse($result, 'ini_set(memory_limit) failed; fix the environment configuration.');
        try {
            $exceeded = process_logs::has_memory_exceeded();
            $this->assertTrue($exceeded);
        } finally {
            ini_set('memory_limit', $original);
        }
    }

    /**
     * has_memory_exceeded returns false when current usage is well below the 80% threshold.
     *
     * @covers \tool_s3logs\task\process_logs::has_memory_exceeded
     */
    public function test_has_memory_exceeded_returns_false_below_threshold(): void {
        $original = ini_get('memory_limit');
        // Set the limit to 200% of current usage so current usage is well under the 80% threshold.
        // Use try/finally to guarantee restoration even if an assertion fails.
        $result = ini_set('memory_limit', (string)(int)ceil(memory_get_usage(true) * 2));
        $this->assertNotFalse($result, 'ini_set(memory_limit) failed; fix the environment configuration.');
        try {
            $exceeded = process_logs::has_memory_exceeded();
            $this->assertFalse($exceeded);
        } finally {
            ini_set('memory_limit', $original);
        }
    }

    /**
     * has_memory_exceeded returns false when the PHP memory limit is unlimited (-1).
     *
     * @covers \tool_s3logs\task\process_logs::has_memory_exceeded
     */
    public function test_has_memory_exceeded_returns_false_when_unlimited(): void {
        $original = ini_get('memory_limit');
        $result = ini_set('memory_limit', '-1');
        $this->assertNotFalse($result, 'ini_set(memory_limit) failed; fix the environment configuration.');
        // Use try/finally to guarantee restoration even if an assertion fails.
        try {
            $exceeded = process_logs::has_memory_exceeded();
            $this->assertFalse($exceeded);
        } finally {
            ini_set('memory_limit', $original);
        }
    }

    /**
     * extract_records stops early and records an early-exit reason (surfaced via mtrace by
     * execute(), after the progress bar) when the memory threshold is exceeded.
     *
     * @covers \tool_s3logs\task\process_logs::extract_records
     * @covers \tool_s3logs\task\process_logs::has_memory_exceeded
     */
    public function test_extract_records_stops_on_memory_exceeded(): void {
        global $DB;
        $this->resetAfterTest();

        $ctx = \context_system::instance();
        $DB->insert_record('logstore_standard_log', (object)[
            'edulevel'          => 0,
            'contextid'         => $ctx->id,
            'contextlevel'      => $ctx->contextlevel,
            'contextinstanceid' => $ctx->instanceid,
            'userid'            => 1,
            'timecreated'       => time() - self::DEFAULT_INTERVAL - 1,
            'courseid'          => 0,
        ]);

        // Do setup allocations first so the memory headroom is predictable when we lower the limit.
        $config   = (object)['courseids' => '', 'coursefiltermode' => 'include'];
        $tempdir  = make_temp_directory('s3logs_test');
        $tempfile = tempnam($tempdir, 's3logs_test_');
        $fp       = fopen($tempfile, 'w');

        $original = ini_get('memory_limit');
        // Set the limit to 120% of current real usage so the 80% threshold is immediately exceeded.
        // Using memory_get_usage(true) matches what has_memory_exceeded() uses internally.
        // Use try/finally to guarantee restoration even if an assertion fails.
        $result = ini_set('memory_limit', (string)(int)ceil(memory_get_usage(true) * 1.2));
        $this->assertNotFalse($result, 'ini_set(memory_limit) must succeed for this test to be valid');
        try {
            // The extract_records() method only records the early-exit reason on the task (consumed by
            // execute() after the progress bar); it doesn't mtrace it itself. Create our own
            // task instance (rather than using invoke_private()) so we can inspect it.
            $task = new process_logs();
            $ref = new \ReflectionMethod(process_logs::class, 'extract_records');
            $ref->setAccessible(true);

            $this->expectOutputRegex('/Getting records older than/');
            $ids = $ref->invokeArgs($task, [time() + 3600, self::DEFAULT_INTERVAL, $fp, $config]);
            fclose($fp);

            $messageprop = new \ReflectionProperty(process_logs::class, 'earlyexitmessage');
            $messageprop->setAccessible(true);

            $this->assertMatchesRegularExpression('/Memory limit threshold.*reached/', $messageprop->getValue($task));
            $this->assertEmpty($ids);
        } finally {
            ini_set('memory_limit', $original);
        }
    }

    /**
     * An empty prefix omits the leading underscore, rather than leaving a stray one behind.
     *
     * @covers \tool_s3logs\task\process_logs::build_keyname
     */
    public function test_keyname_with_empty_prefix(): void {
        $earliest = strtotime('2024-03-15 10:00:00');
        $keyname = $this->invoke_private('build_keyname', ['', $earliest, 10, 20]);

        $this->assertSame('2024-03-15_10_20.csv.gz', $keyname);
        $this->assertStringStartsNotWith('_', $keyname);
        $this->assertStringEndsWith('.csv.gz', $keyname);
    }

    // Vacuum_logstore tests.

    /**
     * vacuum_logstore does nothing and produces no output when the setting is disabled.
     *
     * @covers \tool_s3logs\task\process_logs::vacuum_logstore
     */
    public function test_vacuum_logstore_disabled_does_nothing(): void {
        $this->resetAfterTest();
        set_config('vacuum_after_delete', 0, 'tool_s3logs');
        $config = get_config('tool_s3logs');

        ob_start();
        $this->invoke_private('vacuum_logstore', [$config]);
        $output = ob_get_clean();

        $this->assertStringNotContainsString('VACUUM', $output);
    }

    /**
     * vacuum_logstore silently skips on non-PostgreSQL databases even when enabled.
     *
     * @covers \tool_s3logs\task\process_logs::vacuum_logstore
     */
    public function test_vacuum_logstore_skips_on_non_postgres(): void {
        global $DB;
        $this->resetAfterTest();

        if ($DB->get_dbfamily() === 'postgres') {
            $this->markTestSkipped('Non-PostgreSQL-specific test.');
        }

        set_config('vacuum_after_delete', 1, 'tool_s3logs');
        $config = get_config('tool_s3logs');

        ob_start();
        $this->invoke_private('vacuum_logstore', [$config]);
        $output = ob_get_clean();

        $this->assertStringNotContainsString('VACUUM', $output);
    }

    /**
     * vacuum_logstore issues VACUUM and traces progress on PostgreSQL when enabled.
     *
     * @covers \tool_s3logs\task\process_logs::vacuum_logstore
     */
    public function test_vacuum_logstore_runs_on_postgres(): void {
        global $DB;
        $this->resetAfterTest();

        if ($DB->get_dbfamily() !== 'postgres') {
            $this->markTestSkipped('PostgreSQL-specific test.');
        }

        set_config('vacuum_after_delete', 1, 'tool_s3logs');
        $config = get_config('tool_s3logs');

        ob_start();
        $this->invoke_private('vacuum_logstore', [$config]);
        $output = ob_get_clean();

        // There is no way we can test that the vaccuum run since the test happens in a transaction and a vaccuum cannot run inside
        // a transaction block. But we can at least check that the method attempted to run and handled the error gracefully.
        $this->assertStringContainsString('Running VACUUM', $output);
        $this->assertStringContainsString('ERROR:  VACUUM cannot run inside a transaction block', $output);
    }

    // Slicing tests (backlog broken into files based on the task's cron schedule).

    /**
     * Invoke the private get_slice_cutoff() method on a given task instance.
     *
     * @param process_logs $task Task instance (with cron fields configured as needed).
     * @param int $slicestart Start of the slice being sized.
     * @param int $rangeend The overall archive threshold.
     * @return int
     */
    private function invoke_get_slice_cutoff(process_logs $task, int $slicestart, int $rangeend): int {
        $ref = new \ReflectionMethod(process_logs::class, 'get_slice_cutoff');
        $ref->setAccessible(true);
        return $ref->invokeArgs($task, [$slicestart, $rangeend]);
    }

    /**
     * get_slice_cutoff uses the task's own cron schedule to size the slice: the end of the
     * slice is the next time the task would have run after the slice's start.
     *
     * @covers \tool_s3logs\task\process_logs::get_slice_cutoff
     */
    public function test_get_slice_cutoff_uses_cron_schedule(): void {
        $task = new process_logs();
        // Configure the task to run daily at 01:00.
        $task->set_minute('0');
        $task->set_hour('1');
        $task->set_day('*');
        $task->set_month('*');
        $task->set_day_of_week('*');

        $slicestart = strtotime('2024-01-01 10:00:00');
        $rangeend = strtotime('2024-06-01 00:00:00'); // Far in the future, should not be used.

        $cutoff = $this->invoke_get_slice_cutoff($task, $slicestart, $rangeend);

        // Next 01:00 after 2024-01-01 10:00 is 2024-01-02 01:00.
        $this->assertSame(strtotime('2024-01-02 01:00:00'), $cutoff);
        $this->assertGreaterThan($slicestart, $cutoff);
    }

    /**
     * get_slice_cutoff never returns a time later than the overall archive threshold, even
     * when the next scheduled run is further away than that.
     *
     * @covers \tool_s3logs\task\process_logs::get_slice_cutoff
     */
    public function test_get_slice_cutoff_caps_to_rangeend(): void {
        $task = new process_logs();
        // Configure the task to run weekly, on Saturdays at 01:01 (plugin's default schedule).
        $task->set_minute('1');
        $task->set_hour('1');
        $task->set_day('*');
        $task->set_month('*');
        $task->set_day_of_week('6');

        $slicestart = strtotime('2024-01-01 10:00:00');
        // Less than a day away; well before the next Saturday 01:01 run.
        $rangeend = strtotime('2024-01-01 12:00:00');

        $cutoff = $this->invoke_get_slice_cutoff($task, $slicestart, $rangeend);

        $this->assertSame($rangeend, $cutoff);
    }

    /**
     * get_slice_cutoff falls back to the overall archive threshold if the schedule would
     * not otherwise make forward progress, to guarantee the backlog loop cannot stall.
     *
     * @covers \tool_s3logs\task\process_logs::get_slice_cutoff
     */
    public function test_get_slice_cutoff_safety_net_when_schedule_does_not_advance(): void {
        $slicestart = strtotime('2024-01-01 10:00:00');
        $rangeend = strtotime('2024-06-01 00:00:00');

        // Anonymous subclass simulating a schedule lookup that fails to advance past the
        // slice's start (defensive case; get_next_scheduled_time() should not normally do
        // this, but the safety net must handle it if it ever does).
        $task = new class extends process_logs {
            /**
             * Simulate a cron schedule that does not advance past $now.
             *
             * @param int $now Current time.
             * @return int
             */
            public function get_next_scheduled_time(int $now = 0): int {
                return $now;
            }
        };

        $cutoff = $this->invoke_get_slice_cutoff($task, $slicestart, $rangeend);

        $this->assertSame($rangeend, $cutoff);
    }

    /**
     * get_slice_cutoff falls back to whole calendar-day slices when the task's schedule runs
     * more than once a day (e.g. hourly), so a large backlog is still broken up into
     * sensible daily files rather than one file per run.
     *
     * @covers \tool_s3logs\task\process_logs::get_slice_cutoff
     */
    public function test_get_slice_cutoff_falls_back_to_daily_for_sub_daily_schedule(): void {
        $task = new process_logs();
        // Configure the task to run hourly, on the hour.
        $task->set_minute('0');
        $task->set_hour('*');
        $task->set_day('*');
        $task->set_month('*');
        $task->set_day_of_week('*');

        $slicestart = strtotime('2024-01-01 10:00:00');
        $rangeend = strtotime('2024-06-01 00:00:00'); // Far in the future, should not be used.

        $cutoff = $this->invoke_get_slice_cutoff($task, $slicestart, $rangeend);

        // Rather than the next hourly run (2024-01-01 11:00), the slice should extend to the
        // end of the current calendar day.
        $this->assertSame(strtotime('2024-01-02 00:00:00'), $cutoff);
    }

    /**
     * get_slice_cutoff's daily fallback still respects the overall archive threshold.
     *
     * @covers \tool_s3logs\task\process_logs::get_slice_cutoff
     */
    public function test_get_slice_cutoff_sub_daily_schedule_still_caps_to_rangeend(): void {
        $task = new process_logs();
        $task->set_minute('0');
        $task->set_hour('*');
        $task->set_day('*');
        $task->set_month('*');
        $task->set_day_of_week('*');

        $slicestart = strtotime('2024-01-01 10:00:00');
        // Well before the end of the calendar day.
        $rangeend = strtotime('2024-01-01 14:00:00');

        $cutoff = $this->invoke_get_slice_cutoff($task, $slicestart, $rangeend);

        $this->assertSame($rangeend, $cutoff);
    }

    /**
     * get_slice_cutoff does not apply the daily fallback for schedules that already run at
     * (or slower than) daily frequency, even if the very first step from an arbitrary
     * $slicestart happens to be less than 24 hours away.
     *
     * @covers \tool_s3logs\task\process_logs::get_slice_cutoff
     */
    public function test_get_slice_cutoff_does_not_bump_steady_state_daily_schedule(): void {
        $task = new process_logs();
        // Configure the task to run daily at 01:00: from a 10:00 start, the very next run is
        // only 15 hours away, but the schedule's steady-state period is a full day.
        $task->set_minute('0');
        $task->set_hour('1');
        $task->set_day('*');
        $task->set_month('*');
        $task->set_day_of_week('*');

        $slicestart = strtotime('2024-01-01 10:00:00');
        $rangeend = strtotime('2024-06-01 00:00:00');

        $cutoff = $this->invoke_get_slice_cutoff($task, $slicestart, $rangeend);

        $this->assertSame(strtotime('2024-01-02 01:00:00'), $cutoff);
    }
}
