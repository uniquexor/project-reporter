<?php
    namespace Uniquexor\ProjectReporter;

    use RuntimeException;

    /** One pending refresh per project. No credentials or package data are written to the queue. */
    final class ReportQueue {

        public function __construct( private readonly string $directory ) {

            if ( !is_dir( $directory ) || !is_writable( $directory ) ) {

                throw new RuntimeException( 'Configure a writable private PROJECT_REPORTER_QUEUE directory.' );
            }
        }

        public function enqueue(): void {

            $this->locked( function ( string $path ): void {

                $tmp = $path . '.tmp';
                if ( file_put_contents( $tmp, bin2hex( random_bytes( 16 ) ) ) !== 32 || !rename( $tmp, $path ) ) {

                    throw new RuntimeException( 'Cannot enqueue report.' );
                }
            } );
        }

        public function process( callable $submit ): bool {

            $worker = fopen( $this->directory . '/worker.lock', 'c' );
            if ( !$worker || !flock( $worker, LOCK_EX | LOCK_NB ) ) {

                throw new RuntimeException( 'Cannot acquire reporter worker lock.' );
            }
            try {

                $job = $this->locked( static fn( string $path ) => is_file( $path ) ? file_get_contents( $path ) : null );
                if ( $job === null ) {

                    return false;
                }
                if ( !$job ) {

                    throw new RuntimeException( 'Cannot read pending report.' );
                }
                $submit();
                // A concurrent send must remain pending, even if this refresh succeeded.
                $this->locked( static function ( string $path ) use ( $job ): void {

                    if ( file_get_contents( $path ) === $job && !unlink( $path ) ) {

                        throw new RuntimeException( 'Cannot acknowledge report.' );
                    }
                } );
                return true;
            } finally {

                fclose( $worker );
            }
        }

        private function locked( callable $action ): mixed {

            $lock = fopen( $this->directory . '/queue.lock', 'c' );
            if ( !$lock || !flock( $lock, LOCK_EX ) ) {

                throw new RuntimeException( 'Cannot lock reporter queue.' );
            }
            try {

                clearstatcache();
                return $action( $this->directory . '/pending' );
            } finally {

                fclose( $lock );
            }
        }
    }
