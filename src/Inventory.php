<?php
    namespace Uniquexor\ProjectReporter;

    use RuntimeException;

    final class Inventory {

        /**
         * @param string $root
         * @param array $framework
         * @return array
         */
        public static function collect( string $root, array $framework = [] ): array {

            $groups = [];
            if ( is_file( $root . '/composer.json' ) && is_file( $root . '/composer.lock' ) ) {

                $groups['composer'] = self::composer( $root );
            }

            if ( is_file( $root . '/package.json' ) && is_file( $root . '/package-lock.json' ) ) {

                $groups['npm'] = array_values( self::npmByPath( $root ) );
            }

            if ( !$groups ) {

                throw new RuntimeException( 'Neither Composer nor npm is configured. Expected a manifest and lock file in the project root.' );
            }

            foreach ( $groups as $entries ) {

                if ( count( $entries ) > 5000 ) {

                    throw new RuntimeException( 'Inventory exceeds 5000 packages per group.' );
                }
            }

            return [
                'schema_version' => 1,
                'reporter_version' => '0.1.12',
                'component' => [ 'version' => '0.1.12', 'protocol' => 2, 'capabilities' => [ 'composer.plan', 'npm.plan', 'npm.diagnostic' ] ],
                'environment' => self::environment( $groups, $root ) + $framework,
            ] + $groups;
        }

        /** Match the server report without disclosing local paths to the project endpoint. */
        private static function environment( array $groups, string $root ): array {

            $binary = realpath( PHP_BINARY ) ?: PHP_BINARY;
            $ini = php_ini_loaded_file() ?: '';
            $environment = [
                'php' => PHP_VERSION,
                'php_id' => substr( hash( 'sha256', "php\n$binary\n$ini" ), 0, 24 ),
            ];
            foreach ( [ 'node' => 'npm', 'composer' => 'composer' ] as $kind => $group ) {
                if ( !isset( $groups[$group] ) ) {
                    continue;
                }
                $name = $kind . ( PHP_OS_FAMILY === 'Windows' ? ( $kind === 'node' ? '.exe' : '.phar' ) : '' );
                foreach ( explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) as $dir ) {
                    if ( !$dir ) {
                        continue;
                    }
                    $path = @realpath( $dir . DIRECTORY_SEPARATOR . $name );
                    if ( $path && @is_file( $path ) && ( @is_executable( $path ) || $name === 'composer.phar' ) ) {
                        $environment[$kind . '_id'] = substr( hash( 'sha256', "$kind\n$path\n" ), 0, 24 );
                        break;
                    }
                }
            }
            if ( isset( $groups['npm'] ) ) {
                $environment += UpdatePlan::nodeEnvironment( $root );
            }
            return $environment;
        }

        /**
         * @param string $root
         * @param string $file
         * @return array
         */
        private static function read( string $root, string $file ): array {

            $contents = @file_get_contents( $root . '/' . $file );
            $data = $contents === false ? null : json_decode( $contents, true );
            if ( !is_array( $data ) || !str_starts_with( ltrim( $contents ), '{' ) ) {

                throw new RuntimeException( 'Cannot read valid JSON object from ' . $file );
            }

            return $data;
        }

        /**
         * @param string $root
         * @return array
         */
        private static function composer( string $root ): array {

            $lock = self::read( $root, 'composer.lock' );
            $manifest = self::read( $root, 'composer.json' );
            $direct = ( $manifest['require'] ?? [] ) + ( $manifest['require-dev'] ?? [] );
            $entries = [];
            foreach ( [ 'packages', 'packages-dev' ] as $group ) {

                $packages = $lock[ $group ] ?? ( $group === 'packages-dev' ? [] : null );
                if ( !is_array( $packages ) || !array_is_list( $packages ) ) {

                    throw new RuntimeException( 'Invalid Composer lock file.' );
                }

                foreach ( $packages as $package ) {

                    $name = $package['name'] ?? '';
                    $entry = self::entry( $name, $package['version'] ?? '', $direct, $group === 'packages-dev' );
                    if ( preg_match( '/^dev-.+|.+-dev$/iD', $entry['version'] ) ) {

                        foreach ( [ 'source', 'dist' ] as $type ) {

                            $reference = $package[ $type ]['reference'] ?? null;
                            if ( is_string( $reference ) && preg_match( '/^[a-f0-9]{40}(?:[a-f0-9]{24})?$/iD', $reference ) ) {

                                $entry['reference'] = strtolower( $reference );
                                break;
                            }
                        }
                    }
                    $entries[] = $entry;
                }
            }

            return $entries;
        }

        /**
         * @param string $root
         * @return array
         */
        public static function npmByPath( string $root ): array {

            $lock = self::read( $root, 'package-lock.json' );
            $manifest = self::read( $root, 'package.json' );
            $direct = ( $manifest['dependencies'] ?? [] ) + ( $manifest['optionalDependencies'] ?? [] )
                + ( $manifest['devDependencies'] ?? [] );
            if ( !in_array( $lock['lockfileVersion'] ?? null, [ 2, 3 ], true ) || !is_array( $lock['packages'] ?? null ) ) {

                throw new RuntimeException( 'Expected npm lockfileVersion 2 or 3.' );
            }

            $entries = [];
            foreach ( $lock['packages'] as $path => $package ) {

                if ( !preg_match( '~(?:^|/)node_modules/((?:@[^/]+/)?[^/]+)$~D', $path, $match ) || !empty( $package['link'] ) ) {

                    continue;
                }

                $name = $package['name'] ?? $match[1];
                $requirements = $path === 'node_modules/' . $name ? $direct : [];
                $entries[ $path ] = self::entry( $name, $package['version'] ?? '', $requirements, $package['dev'] ?? false );
            }

            return $entries;
        }

        /**
         * @param string $name
         * @param string $version
         * @param array $direct
         * @param bool $dev
         * @return array
         */
        private static function entry( string $name, string $version, array $direct, bool $dev ): array {

            if ( strlen( $name ) > 255 || !preg_match( '~^@?[a-z0-9._-]+(?:/[a-z0-9._-]+)?$~iD', $name )
                || strlen( $version ) > 255 || !preg_match( '~^[a-z0-9._+/-]+$~iD', $version ) ) {

                throw new RuntimeException( 'Invalid package name or non-portable version in lock file.' );
            }

            // Manifests may contain authenticated Git URLs or local paths instead of semver ranges.
            $constraint = $direct[ $name ] ?? null;
            if ( !is_string( $constraint ) || !preg_match( '/^[a-z0-9 .,*~^|<>=!+_-]{1,255}$/iD', $constraint ) ) {

                $constraint = null;
            }

            return [
                'name' => $name,
                'version' => $version,
                'constraint' => $constraint,
                'dev' => $dev,
                'direct' => isset( $direct[ $name ] ),
            ];
        }
    }
