<?php
    namespace Uniquexor\ProjectReporter;

    use RuntimeException;

    final class Reporter {

        /**
         * @param string $url
         * @param string $token
         * @param bool $allow_http
         */
        public function __construct(
            private readonly string $url,
            private readonly string $token,
            bool $allow_http = false
        ) {

            $parts = parse_url( $url );
            $scheme = $parts['scheme'] ?? '';
            if ( !filter_var( $url, FILTER_VALIDATE_URL ) || isset( $parts['user'] ) || isset( $parts['fragment'] )
                || !( $scheme === 'https' || ( $allow_http && $scheme === 'http' ) ) ) {

                throw new RuntimeException( 'Set PROJECT_REPORTER_URL to an HTTPS endpoint.' );
            }

            if ( !preg_match( '/^[0-9a-f]{64}$/D', $token ) ) {

                throw new RuntimeException( 'Invalid PROJECT_REPORTER_TOKEN.' );
            }
        }

        /**
         * @return self
         */
        public static function fromEnvironment(): self {

            $get = static fn( string $name ): string => (string) ( $_ENV[ $name ] ?? getenv( $name ) );
            return new self(
                $get( 'PROJECT_REPORTER_URL' ),
                $get( 'PROJECT_REPORTER_TOKEN' ),
                $get( 'PROJECT_REPORTER_ALLOW_HTTP' ) === '1'
            );
        }

        /**
         * @param array $inventory
         * @param bool $test
         */
        public function send( array $inventory, bool $test = false ): void {

            if ( $test ) {

                $inventory['validate_only'] = true;
            }

            $body = json_encode( $inventory, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
            if ( strlen( $body ) > 1048576 ) {

                throw new RuntimeException( 'Inventory exceeds 1 MiB.' );
            }

            $curl = curl_init( $this->url );
            curl_setopt_array( $curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'Authorization: Bearer ' . $this->token,
                ],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_RETURNTRANSFER => true,
            ] );

            for ( $attempt = 0; $attempt < 2; $attempt++ ) {

                $result = curl_exec( $curl );
                $code = curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
                if ( $attempt || ( $result !== false && !in_array( $code, [ 502, 503, 504 ], true ) ) ) {

                    break;
                }

                sleep( 1 );
            }

            if ( $result === false ) {

                throw new RuntimeException( 'Transport error ' . curl_errno( $curl ) );
            }

            if ( $code === 422 && isset( $inventory['component'] ) ) {
                unset( $inventory['component'] );
                $this->send( $inventory, $test );
                return;
            }
            if ( $code === 422 && isset( $inventory['npm_diagnostic'] ) ) {

                unset( $inventory['npm_diagnostic'] );
                $this->send( $inventory, $test );
                return;
            }
            if ( $code === 422 && isset( $inventory['environment']['php_id'] ) ) {
                unset( $inventory['environment']['php_id'], $inventory['environment']['node_id'], $inventory['environment']['composer_id'] );
                $this->send( $inventory, $test );
                return;
            }
            // Dashboards with the original 0.1.5 reason list reject the new code.
            if ( $code === 422 && ( $inventory['plan_errors']['npm'] ?? null ) === 'engine_mismatch' ) {

                $inventory['plan_errors']['npm'] = 'command_failed';
                $this->send( $inventory, $test );
                return;
            }
            $data = json_decode( $result, true );
            $valid = $test ? ( $data['validated'] ?? null ) === true : is_int( $data['reported_at'] ?? null );
            if ( $code !== 200 || !$valid ) {

                throw new RuntimeException( 'Unexpected dashboard response (HTTP ' . $code . ').' );
            }
        }
    }
