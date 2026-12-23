<?php
    namespace Uniquexor\ProjectReporter;

    final class UpdatePlan {

        /** Probe the same launchers and working directory used for dependency checks. */
        public static function nodeEnvironment( string $root ): array {

            $versions = [];
            foreach ( [ 'node', 'npm' ] as $tool ) {
                [ $output, $error ] = self::run( $root, [ $tool, '--version' ], false, 8 );
                if ( $error || !preg_match( '/^v?(\d{1,3}\.\d{1,3}\.\d{1,3})$/D', trim( $output ), $match ) ) {
                    return [];
                }
                $versions[$tool] = $match[1];
            }
            return $versions;
        }

        /** A missing candidate means unknown. A null candidate means the solver found no upgrade. */
        public static function collect( string $root, array $inventory, ?string &$npmHint = null ): array {

            $npmHint = null;
            $tasks = [];
            if ( !empty( $inventory['npm'] ) ) {
                $tasks[] = self::checkNpm( $root, $inventory, $npmHint );
            }
            if ( isset( $inventory['composer'] ) ) {
                $tasks[] = self::checkComposer( $root, $inventory );
            }
            self::wait( $tasks );
            return $inventory;
        }

        // Poll both processes so each keeps its own deadline and output limit.
        private static function wait( array $tasks ): void {

            foreach ( $tasks as $task ) {
                $task->rewind();
            }
            while ( $tasks ) {
                $tasks = array_filter( $tasks, static fn( $task ) => $task->valid() );
                if ( $tasks ) {
                    usleep( 100000 );
                    foreach ( $tasks as $task ) {
                        $task->next();
                    }
                }
            }
        }

        private static function checkComposer( string $root, array &$inventory ): \Generator {

            $options = [ '--no-ansi', '--no-plugins', '--no-scripts', '--no-interaction' ];
            [ $output, $error ] = yield from self::process( $root, [
                'composer', 'update', '--dry-run', '--no-install', '--no-audit', '--no-progress', ...$options,
            ] );
            $inventory['composer'] = self::composer( $inventory['composer'], $output );
            if ( $inventory['composer'] && !array_key_exists( 'candidate', $inventory['composer'][0] ) ) {

                $inventory['plan_errors']['composer'] = $error ?? 'unrecognized_output';
            }
            [ $audit ] = yield from self::process( $root, [ 'composer', 'audit', '--locked', '--format=json', ...$options ], true );
            $inventory['composer'] = self::audit( $inventory['composer'], $audit );
        }

        private static function checkNpm( string $root, array &$inventory, ?string &$npmHint ): \Generator {

            // Keep the marker outside the checkout. Never extend the interval on a cache hit.
            $home = getenv( 'HOME' ) ?: getenv( 'USERPROFILE' );
            $marker = null;
            $warm = false;
            if ( $home && is_dir( $home ) ) {
                $dir = $home . '/.cache/project-reporter';
                if ( is_dir( $dir ) || @mkdir( $dir, 0700, true ) ) {
                    $marker = $dir . '/npm-' . hash( 'sha256', realpath( $root ) ?: $root );
                    $key = hash( 'sha256', json_encode( [
                        @hash_file( 'sha256', "$root/package.json" ), @hash_file( 'sha256', "$root/package-lock.json" ),
                        @hash_file( 'sha256', "$root/.npmrc" ), @hash_file( 'sha256', "$home/.npmrc" ),
                        $inventory['environment']['node'] ?? null, $inventory['environment']['npm'] ?? null,
                    ] ) );
                    clearstatcache( true, $marker );
                    $age = time() - (int) @filemtime( $marker );
                    $warm = $age >= 0 && $age < 900 && @file_get_contents( $marker ) === $key;
                }
            }
            $args = [
                'npm', 'update', '--ignore-scripts', '--engine-strict', '--json', '--no-progress',
                '--no-audit', '--no-fund', '--no-color', '--fetch-retries=1',
            ];
            $error = null;
            $diagnostic = [];
            if ( is_dir( $root . '/node_modules' ) ) {

                [ $output, $error ] = yield from self::runNpm( $root, [
                    ...$args, '--dry-run', $warm ? '--prefer-offline' : '--prefer-online',
                ], $npmHint );
                if ( $error === null ) {

                    $inventory['npm'] = self::npm( $inventory['npm'], $output, $diagnostic );
                }
            }
            // Some npm versions report change counts without parseable package details.
            if ( $error === null && !array_key_exists( 'candidate', $inventory['npm'][0] ) ) {

                $args[] = $warm || isset( $output ) ? '--prefer-offline' : '--prefer-online';
                [ $inventory['npm'], $error ] = yield from self::lockPlan( $root, $inventory['npm'], $args, $npmHint, $diagnostic );
            }
            if ( $diagnostic ) {

                $inventory['npm_diagnostic'] = $diagnostic;
            }
            if ( !array_key_exists( 'candidate', $inventory['npm'][0] ) ) {

                $inventory['plan_errors']['npm'] = $error ?? 'unrecognized_output';
                if ( $warm ) {
                    @unlink( $marker );
                }
            } elseif ( $marker !== null && !$warm ) {
                @file_put_contents( $marker, $key, LOCK_EX );
            }
        }

        // npm reports zero changes in lock-only dry runs. Let it write only to a private scratch directory.
        private static function lockPlan( string $root, array $entries, array $args, ?string &$npmHint, array &$diagnostic ): \Generator {

            $dir = sys_get_temp_dir() . '/project-reporter-' . bin2hex( random_bytes( 16 ) );
            if ( !@mkdir( $dir, 0700 ) ) {

                return [ $entries, 'tempfile_failed' ];
            }
            $files = [ 'package.json', 'package-lock.json' ];
            if ( is_file( $root . '/.npmrc' ) ) {

                $files[] = '.npmrc';
            }
            try {

                foreach ( $files as $file ) {

                    if ( !@copy( $root . '/' . $file, $dir . '/' . $file ) ) {

                        return [ $entries, 'tempfile_failed' ];
                    }
                }
                $stage = 'invalid_copy';
                $before = Inventory::npmByPath( $dir );
                if ( array_values( $before ) !== $entries ) {

                    $diagnostic['lock'] = 'inventory_changed';
                    return [ $entries, 'unrecognized_output' ];
                }
                [ , $error ] = yield from self::runNpm( $dir, [
                    ...$args, '--package-lock-only', '--package-lock=true', '--dry-run=false', '--include=dev', '--global=false',
                ], $npmHint );
                if ( $error !== null ) {

                    return [ $entries, $error ];
                }
                $stage = 'invalid_result';
                return [ self::compareLocks( $before, Inventory::npmByPath( $dir ) ), null ];
            } catch ( \RuntimeException ) {

                $diagnostic['lock'] = $stage;
                return [ $entries, 'unrecognized_output' ];
            } finally {

                foreach ( $files as $file ) {

                    @unlink( $dir . '/' . $file );
                }
                @rmdir( $dir );
            }
        }

        /** Match by installation path so that nested copies of the same package keep their own targets. */
        public static function compareLocks( array $before, array $after ): array {

            foreach ( $before as $path => $entry ) {

                $next = $after[ $path ] ?? null;
                $upgrade = $next && $entry['name'] === $next['name'] && version_compare( $next['version'], $entry['version'], '>' );
                $before[ $path ]['candidate'] = $upgrade ? $next['version'] : null;
            }
            return array_values( $before );
        }

        public static function composer( array $entries, string $output ): array {

            $updates = [];
            if ( !preg_match( '/^Nothing to modify in lock file\s*$/m', $output ) ) {

                if ( !preg_match( '/^Lock file operations: \d+ installs?, (\d+) updates?,/m', $output, $summary ) ) {

                    return $entries;
                }
                $pattern = '/^\s*- (Upgrading|Downgrading) (\S+) \([^()\r\n]+ => ([a-z0-9._+\/-]+(?: [a-f0-9]{7,64})?)\)/im';
                preg_match_all( $pattern, $output, $matches, PREG_SET_ORDER );
                if ( count( $matches ) !== (int) $summary[1] ) {

                    return $entries;
                }
                foreach ( $matches as [ , $action, $name, $target ] ) {

                    if ( $action === 'Upgrading' ) {

                        $updates[ $name ] = $target;
                    }
                }
            }
            foreach ( $entries as $i => $entry ) {

                $entries[ $i ]['candidate'] = $updates[ $entry['name'] ] ?? null;
            }
            return $entries;
        }

        public static function audit( array $entries, string $output ): array {

            $advisories = json_decode( $output, true )['advisories'] ?? null;
            if ( !is_array( $advisories ) ) {

                return $entries;
            }
            foreach ( $entries as $i => $entry ) {

                $ids = array_column( $advisories[ $entry['name'] ] ?? [], 'advisoryId' );
                $entries[ $i ]['composer_audit'] = array_values( preg_grep( '/^PKSA-[a-z0-9-]{1,60}$/iD', $ids ) );
            }
            return $entries;
        }

        public static function npm( array $entries, string $output, ?array &$diagnostic = null ): array {

            $diagnostic = [];
            // npm 11 includes nested objects inside the summary.
            $start = strpos( $output, '{' );
            if ( $start === false ) {

                $diagnostic['dry_run'] = trim( $output ) === '' ? 'empty_output' : 'missing_json';
                return $entries;
            }
            $summary = json_decode( substr( $output, $start ), true );
            if ( !is_array( $summary ) ) {

                $diagnostic['dry_run'] = 'invalid_json';
                return $entries;
            }
            if ( !is_int( $summary['changed'] ?? null ) || $summary['changed'] < 0 || $summary['changed'] > 4194304 ) {

                $diagnostic['dry_run'] = 'invalid_count';
                return $entries;
            }
            $matches = [];
            $list = $summary['change'] ?? [];
            $validList = is_array( $list ) && array_is_list( $list );
            if ( $validList ) {

                foreach ( $list as $change ) {

                    $name = $change['from']['name'] ?? null;
                    $current = $change['from']['version'] ?? null;
                    $target = $change['to']['version'] ?? null;
                    if ( is_string( $name ) && $name !== '' && $name === ( $change['to']['name'] ?? null )
                        && is_string( $current ) && $current !== ''
                        && is_string( $target ) && preg_match( '/^[a-z0-9._+-]+$/iD', $target ) ) {

                        $matches[] = [ $name, $current, $target ];
                    }
                }
            }
            // Older npm versions print individual changes before the JSON summary.
            if ( !$validList || count( $list ) !== $summary['changed'] || count( $matches ) !== $summary['changed'] ) {

                preg_match_all( '/^change (\S+) (\S+) => ([a-z0-9._+-]+)\s*$/im', substr( $output, 0, $start ), $lines, PREG_SET_ORDER );
                if ( $summary['changed'] !== count( $lines ) ) {

                    $diagnostic = [ 'dry_run' => 'count_mismatch', 'changed' => $summary['changed'], 'parsed' => max( count( $matches ), count( $lines ) ) ];
                    return $entries;
                }
                $matches = [];
                foreach ( $lines as [ , $name, $current, $target ] ) {

                    $matches[] = [ $name, $current, $target ];
                }
            }
            $changes = [];
            foreach ( $matches as [ $name, $current, $target ] ) {

                if ( version_compare( $target, $current, '>' ) ) {

                    $changes[ $name ][ $current ][] = $target;
                }
            }
            foreach ( $entries as $i => $entry ) {

                $name = $entry['name'];
                $version = $entry['version'];
                $entries[ $i ]['candidate'] = empty( $changes[ $name ][ $version ] )
                    ? null : array_shift( $changes[ $name ][ $version ] );
            }
            return $entries;
        }

        private static function runNpm( string $root, array $args, ?string &$hint ): \Generator {

            [ $output, $error ] = yield from self::process( $root, $args );
            if ( $error === 'command_failed' ) {

                $hint = self::engineHint( $output );
                return [ '', $hint === null ? $error : 'engine_mismatch' ];
            }
            return [ $output, $error ];
        }

        /** Keep npm diagnostics local. Only print validated version fields from the error. */
        public static function engineHint( string $output ): ?string {

            $error = json_decode( $output, true )['error'] ?? null;
            if ( ( $error['code'] ?? null ) !== 'EBADENGINE' ) {

                return null;
            }
            $detail = is_string( $error['detail'] ?? null ) ? $error['detail'] : '';
            $versions = [];
            foreach ( [ 'Required', 'Actual' ] as $key ) {

                if ( preg_match( '/^' . $key . ':[ \t]*(\{[^\r\n]*\})/m', $detail, $match ) ) {

                    $versions[ $key ] = json_decode( $match[1], true );
                }
            }
            $lines = [ 'Incompatible Node.js or npm version (EBADENGINE).' ];
            foreach ( [ 'node' => 'Node.js', 'npm' => 'npm' ] as $key => $label ) {

                $required = $versions['Required'][ $key ] ?? null;
                $actual = $versions['Actual'][ $key ] ?? null;
                if ( is_string( $required ) && preg_match( '/^[0-9vxX.*<>~=^| +_-]{1,120}$/D', $required )
                    && is_string( $actual ) && preg_match( '/^v?[0-9.]{1,40}$/D', $actual ) ) {

                    $lines[] = "$label: running $actual, required $required.";
                }
            }
            $lines[] = 'Select compatible versions in the reporter PATH. Check node -v and npm -v, then rerun send.';
            return implode( PHP_EOL, $lines );
        }

        /** Capture only machine-readable results. Never include command diagnostics or repository URLs in the report. */
        private static function run( string $root, array $args, bool $audit = false, int $seconds = 180 ): array {

            $task = self::process( $root, $args, $audit, $seconds );
            self::wait( [ $task ] );
            return $task->getReturn();
        }

        private static function process( string $root, array $args, bool $audit = false, int $seconds = 180 ): \Generator {

            if ( !function_exists( 'proc_open' ) ) {

                return [ '', 'proc_open_unavailable' ];
            }
            $file = @tmpfile();
            if ( !$file ) {

                return [ '', 'tempfile_failed' ];
            }
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $errors = $args[0] === 'composer' && !$audit ? [ 'redirect', 1 ] : [ 'file', $null, 'w' ];
            $argsForNpm = $args[0] === 'npm';
            if ( PHP_OS_FAMILY === 'Windows' ) {

                // Quoting the launcher name can break npm.cmd's %~dp0 lookup. Only fixed CLI flags belong here.
                $args = 'cmd.exe /d /c ' . implode( ' ', $args );
            }
            $process = @proc_open( $args, [ [ 'file', $null, 'r' ], $file, $errors ], $pipes, $root );
            if ( !is_resource( $process ) ) {

                return [ '', 'start_failed' ];
            }
            $deadline = time() + $seconds;
            try {
                while ( ( $status = proc_get_status( $process ) )['running'] ) {
                    $timeout = time() >= $deadline;
                    if ( $timeout || fstat( $file )['size'] > 4194304 ) {
                        return [ '', $timeout ? 'timeout' : 'output_limit' ];
                    }
                    yield;
                }
            } finally {
                if ( $status['running'] ?? true ) {
                    proc_terminate( $process, 9 );
                }
                proc_close( $process );
            }
            if ( fstat( $file )['size'] > 4194304 ) {
                return [ '', 'output_limit' ];
            }
            if ( !in_array( $status['exitcode'], $audit ? [ 0, 1, 2, 3 ] : [ 0 ], true ) ) {

                if ( in_array( $status['exitcode'], [ 127, 9009 ], true ) ) {

                    return [ '', 'command_not_found' ];
                }
                rewind( $file );
                return [ $argsForNpm ? (string) stream_get_contents( $file, 4194304 ) : '', 'command_failed' ];
            }
            rewind( $file );
            return [ (string) stream_get_contents( $file, 4194304 ), null ];
        }
    }
