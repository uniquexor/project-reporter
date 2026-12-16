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

                $data = Inventory::collect( $root, $framework );
                if ( $action === 'preview' ) {

                    echo json_encode( $data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
                    return 0;
                }

                $reporter = Reporter::fromEnvironment();
                if ( $action === 'status' ) {

                    foreach ( [ 'composer', 'npm' ] as $group ) {

                        echo $group . ': ' . ( isset( $data[ $group ] ) ? count( $data[ $group ] ) : 'absent' ) . PHP_EOL;
                    }

                    echo "Local configuration OK.\n";
                    return 0;
                }

                $data = UpdatePlan::collect( $root, $data );
                foreach ( [ 'composer', 'npm' ] as $group ) {

                    if ( !empty( $data[ $group ] ) && !array_key_exists( 'candidate', $data[ $group ][0] ) ) {

                        fwrite( STDERR, "Cannot determine available $group updates. Sending inventory without a plan.\n" );
                    }
                }
                $reporter->send( $data, $action === 'test' );
                echo $action === 'test' ? "Inventory validated.\n" : "Inventory submitted.\n";
                return 0;
            } catch ( RuntimeException $error ) {

                fwrite( STDERR, $error->getMessage() . PHP_EOL );
            } catch ( Throwable ) {

                fwrite( STDERR, "Cannot process inventory. Check project manifests and PHP extensions.\n" );
            }

            return 1;
        }
    }
