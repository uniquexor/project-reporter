<?php
    if ( in_array( '--dry-run', $argv, true ) ) {

        if ( is_file( 'fail-dry-run' ) ) {

            exit( 1 );
        }
        echo '{"changed":1}';
        exit;
    }
    if ( !in_array( '--package-lock-only', $argv, true ) || !str_starts_with( basename( getcwd() ), 'project-reporter-' ) ) {

        exit( 1 );
    }
    $lock = json_decode( file_get_contents( 'package-lock.json' ), true, flags: JSON_THROW_ON_ERROR );
    $lock['packages']['node_modules/@example/ui']['version'] = '3.2.0';
    file_put_contents( 'package-lock.json', json_encode( $lock, JSON_THROW_ON_ERROR ) );
