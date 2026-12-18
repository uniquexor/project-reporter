<?php
    namespace Uniquexor\ProjectReporter;

    use RuntimeException;
    use Throwable;

    final class Command {

        /**
         * @param string $action
         * @param string $root
         * @param array $framework
         * @return int
         */
        public static function run( string $action, string $root, array $framework = [] ): int {

            try {

                if ( !in_array( $action, [ 'preview', 'status', 'test', 'send' ], true ) ) {

                    throw new RuntimeException( 'Usage: project-reporter preview|status|test|send' );
                }

                if ( $action !== 'send' ) {

                    $data = Inventory::collect( $root, $framework );
                }
                if ( $action === 'preview' ) {

                    echo json_encode( $data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
                    return 0;
                }

                $reporter = Reporter::fromEnvironment();
                if ( $action === 'status' ) {

                    self::printCounts( $data );
                    echo "Local configuration OK.\n";
                    return 0;
                }

                if ( $action === 'test' ) {

                    self::printCounts( $data );
                    $reporter->send( $data, true );
                    echo "Inventory validated.\n";
                    return 0;
                }
                $directory = $_ENV['PROJECT_REPORTER_QUEUE'] ?? getenv( 'PROJECT_REPORTER_QUEUE' );
                $queue = $directory ? new ReportQueue( $directory ) : null;
                $worker = getenv( 'PROJECT_REPORTER_WORKER' ) === '1';
                if ( $queue && !$worker ) {

                    $queue->enqueue();
                    echo "Inventory queued for background checks and submission.\n";
                    return 0;
                }
                if ( $worker && !$queue ) {

                    throw new RuntimeException( 'PROJECT_REPORTER_QUEUE is required for the worker.' );
                }
                $submit = static function () use ( $reporter, $root, $framework ): void {

                    $data = Inventory::collect( $root, $framework );
                    self::printCounts( $data );
                    $data = UpdatePlan::collect( $root, $data, $npmHint );
                    $detail = $data['npm_diagnostic'] ?? [];
                    if ( isset( $detail['dry_run'] ) ) {

                        $reason = match ( $detail['dry_run'] ) {
                            'empty_output' => 'no output',
                            'missing_json' => 'no JSON summary',
                            'invalid_json' => 'invalid JSON summary',
                            'invalid_count' => 'missing or invalid changed count',
                            'count_mismatch' => "reported {$detail['changed']} changes, parsed {$detail['parsed']}",
                        };
                        $result = isset( $data['plan_errors']['npm'] ) ? 'failed' : 'succeeded';
                        fwrite( STDERR, "npm dry run: $reason. Lock comparison $result.\n" );
                    }
                    if ( isset( $detail['lock'] ) ) {

                        $reason = match ( $detail['lock'] ) {
                            'invalid_copy' => 'cannot read the copied npm files',
                            'inventory_changed' => 'the copied packages differ from the original inventory',
                            'invalid_result' => 'cannot read the updated lock file',
                        };
                        fwrite( STDERR, "npm lock comparison: $reason.\n" );
                    }
                    foreach ( [ 'composer', 'npm' ] as $group ) {

                        if ( !empty( $data[ $group ] ) && !array_key_exists( 'candidate', $data[ $group ][0] ) ) {

                            $reason = $data['plan_errors'][ $group ] ?? 'unrecognized_output';
                            if ( $group === 'npm' && $npmHint !== null ) {

                                fwrite( STDERR, $npmHint . PHP_EOL );
                            } else {

                                fwrite( STDERR, "Cannot determine available $group updates ($reason).\n" );
                            }
                            fwrite( STDERR, "Sending inventory without the $group update plan.\n" );
                        }
                    }
                    $reporter->send( $data );
                    echo "Inventory submitted.\n";
                };
                if ( $queue ) {

                    $queue->process( $submit );
                } else {

                    $submit();
                }
                return 0;
            } catch ( RuntimeException $error ) {

                fwrite( STDERR, $error->getMessage() . PHP_EOL );
            } catch ( Throwable ) {

                fwrite( STDERR, "Cannot process inventory. Check project manifests and PHP extensions.\n" );
            }

            return 1;
        }

        private static function printCounts( array $data ): void {

            foreach ( [ 'composer', 'npm' ] as $group ) {

                echo $group . ': ' . ( isset( $data[ $group ] ) ? count( $data[ $group ] ) : 'not configured' ) . PHP_EOL;
            }
        }
    }
