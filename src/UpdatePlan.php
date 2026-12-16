<?php
    namespace Uniquexor\ProjectReporter;

    final class UpdatePlan {

        /** A missing candidate means unknown. A null candidate means the solver found no upgrade. */
        public static function collect( string $root, array $inventory ): array {

            if ( isset( $inventory['composer'] ) ) {

                $options = [ '--no-ansi', '--no-plugins', '--no-scripts', '--no-interaction' ];
                $output = self::run( $root, [
                    'composer', 'update', '--dry-run', '--no-install', '--no-audit', '--no-progress', ...$options,
                ] );
                $inventory['composer'] = self::composer( $inventory['composer'], $output );
                $audit = self::run( $root, [ 'composer', 'audit', '--locked', '--format=json', ...$options ], true );
                $inventory['composer'] = self::audit( $inventory['composer'], $audit );
            }
            if ( isset( $inventory['npm'] ) && is_dir( $root . '/node_modules' ) ) {

                $output = self::run( $root, [
                    'npm', 'update', '--dry-run', '--ignore-scripts', '--engine-strict', '--json', '--no-progress',
                    '--no-audit', '--no-fund', '--no-color', '--fetch-retries=1',
                ] );
                $inventory['npm'] = self::npm( $inventory['npm'], $output );
            }
            return $inventory;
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

        public static function npm( array $entries, string $output ): array {

            $start = strrpos( $output, '{' );
            $summary = $start === false ? null : json_decode( substr( $output, $start ), true );
            preg_match_all( '/^change (\S+) (\S+) => ([a-z0-9._+-]+)\s*$/im', $output, $matches, PREG_SET_ORDER );
            if ( ( $summary['changed'] ?? null ) !== count( $matches ) ) {

                return $entries;
            }
            $changes = [];
            foreach ( $matches as [ , $name, $current, $target ] ) {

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

        /** Capture only machine-readable results. Never include command diagnostics or repository URLs in the report. */
        private static function run( string $root, array $args, bool $audit = false ): string {

            if ( !function_exists( 'proc_open' ) ) {

                return '';
            }
            $file = @tmpfile();
            if ( !$file ) {

                return '';
            }
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $errors = $args[0] === 'composer' && !$audit ? [ 'redirect', 1 ] : [ 'file', $null, 'w' ];
            if ( PHP_OS_FAMILY === 'Windows' ) {

                // Composer and npm are normally installed as .bat and .cmd launchers. Arguments above are fixed.
                $args = [ 'cmd.exe', '/d', '/c', ...$args ];
            }
            $process = @proc_open( $args, [ [ 'file', $null, 'r' ], $file, $errors ], $pipes, $root );
            if ( !is_resource( $process ) ) {

                return '';
            }
            $deadline = time() + 180;
            while ( ( $status = proc_get_status( $process ) )['running'] ) {

                if ( time() >= $deadline || fstat( $file )['size'] > 4194304 ) {

                    proc_terminate( $process, 9 );
                    proc_close( $process );
                    return '';
                }
                usleep( 100000 );
            }
            proc_close( $process );
            if ( !in_array( $status['exitcode'], $audit ? [ 0, 1, 2, 3 ] : [ 0 ], true ) ) {

                return '';
            }
            rewind( $file );
            return (string) stream_get_contents( $file, 4194304 );
        }
    }
