<?php
    use Uniquexor\ProjectReporter\Inventory;
    use Uniquexor\ProjectReporter\Reporter;
    use Uniquexor\ProjectReporter\ReportQueue;
    use Uniquexor\ProjectReporter\UpdatePlan;

    require __DIR__ . '/../vendor/autoload.php';

    $inventory = Inventory::collect( __DIR__ . '/fixture' );
    if ( getenv( 'TEST_NODE_VERSION' ) && ( ( $inventory['environment']['node'] ?? null ) !== getenv( 'TEST_NODE_VERSION' )
        || ( $inventory['environment']['npm'] ?? null ) !== getenv( 'TEST_NPM_VERSION' ) ) ) {
        throw new RuntimeException( 'Project Node.js and npm versions do not match PATH.' );
    }
    $runtimeId = substr( hash( 'sha256', "php\n" . ( realpath( PHP_BINARY ) ?: PHP_BINARY ) . "\n" . ( php_ini_loaded_file() ?: '' ) ), 0, 24 );
    if ( $inventory['environment']['php_id'] !== $runtimeId || $inventory['reporter_version'] !== '0.1.8' ) {
        throw new RuntimeException( 'Runtime identification failed.' );
    }
    $composer = $inventory['composer'];
    $npm = $inventory['npm'];
    if ( count( $composer ) !== 4 || !$composer[0]['direct'] || $composer[1]['direct'] || !$composer[2]['dev']
        || isset( $composer[0]['reference'] ) || isset( $composer[3]['reference'] )
        || $composer[1]['reference'] !== str_repeat( 'a', 40 ) || $composer[2]['reference'] !== str_repeat( 'b', 40 )
        || str_contains( json_encode( $inventory ), 'example.invalid' ) ) {

        throw new RuntimeException( 'Unexpected Composer inventory.' );
    }

    if ( count( $npm ) !== 3 || $npm[0]['constraint'] !== '^3' || $npm[1]['constraint'] !== null
        || $npm[2]['direct'] || !$npm[2]['dev'] || $npm[2]['name'] !== '@example/ui' ) {

        throw new RuntimeException( 'Unexpected npm inventory.' );
    }

    $root = __DIR__ . '/inventory-' . bin2hex( random_bytes( 6 ) );
    mkdir( $root, 0700 );
    try {

        if ( UpdatePlan::collect( $root, [ 'npm' => [] ] ) !== [ 'npm' => [] ] ) {

            throw new RuntimeException( 'An empty npm inventory needs no solver.' );
        }

        $files = [ 'composer.json', 'composer.lock', 'package.json', 'package-lock.json' ];
        foreach ( $files as $file ) {

            copy( __DIR__ . '/fixture/' . $file, $root . '/' . $file );
        }
        foreach ( $files as $file ) {

            unlink( $root . '/' . $file );
            $partial = Inventory::collect( $root );
            $missing = str_starts_with( $file, 'composer' ) ? 'composer' : 'npm';
            $expected = $inventory;
            unset( $expected[ $missing ] );
            unset( $expected['environment'][ $missing === 'npm' ? 'node_id' : 'composer_id' ] );
            if ( $missing === 'npm' ) {
                unset( $expected['environment']['node'], $expected['environment']['npm'] );
            }
            if ( $partial !== $expected ) {

                throw new RuntimeException( 'Unexpected inventory without ' . $file );
            }
            copy( __DIR__ . '/fixture/' . $file, $root . '/' . $file );
        }
        file_put_contents( $root . '/package.json', '{invalid' );
        try {

            Inventory::collect( $root );
            throw new LogicException( 'Malformed manifest was ignored.' );
        } catch ( RuntimeException $error ) {

            if ( !str_contains( $error->getMessage(), 'package.json' ) ) {

                throw $error;
            }
        }
    } finally {

        foreach ( glob( $root . '/*' ) as $file ) {

            unlink( $file );
        }
        rmdir( $root );
    }

    $plan = UpdatePlan::composer( $composer, "Nothing to modify in lock file\n" );
    if ( count( array_column( $plan, 'candidate' ) ) !== 4 || array_filter( array_column( $plan, 'candidate' ) ) ) {

        throw new RuntimeException( 'No compatible upgrades.' );
    }
    $output = "Lock file operations: 0 installs, 2 updates, 0 removals\n"
        . "  - Upgrading example/support (dev-main aaaaaaa => dev-main bbbbbbb)\n"
        . "  - Downgrading example/app (1.1.0 => 1.0.0)\n";
    $plan = UpdatePlan::composer( $composer, $output );
    if ( $plan[1]['candidate'] !== 'dev-main bbbbbbb' || $plan[0]['candidate'] !== null
        || array_key_exists( 'candidate', UpdatePlan::composer( $composer, 'Failed' )[0] ) ) {

        throw new RuntimeException( 'Invalid Composer plan.' );
    }
    $audit = UpdatePlan::audit( $plan, '{"advisories":{"example/app":[{"advisoryId":"PKSA-test"}]}}' );
    if ( $audit[0]['composer_audit'] !== [ 'PKSA-test' ] || $audit[1]['composer_audit'] !== [] ) {

        throw new RuntimeException( 'Invalid audit result.' );
    }
    $output = "change @example/ui 3.1.1 => 3.2.0\n" . '{"added":5,"changed":1}';
    $nested = "change @example/ui 3.1.1 => 3.2.0\n" . '{"change":[{"from":{"version":"3.1.1"}}],"changed":1}';
    if ( UpdatePlan::npm( $npm, $nested ) !== UpdatePlan::npm( $npm, $output ) ) {

        throw new RuntimeException( 'Nested npm summary was not recognized.' );
    }

    $failure = [ 'code' => 'EBADENGINE', 'detail' => "private text\nRequired: {\"node\":\">=22\"}\nActual:   {\"node\":\"v20.20.0\",\"npm\":\"11.12.1\"}" ];
    $hint = UpdatePlan::engineHint( json_encode( [ 'error' => $failure ] ) );
    if ( !str_contains( $hint, 'Node.js: running v20.20.0, required >=22' ) || !str_contains( $hint, 'PATH' )
        || str_contains( $hint, 'private' ) || UpdatePlan::engineHint( '{"error":{"code":"ERESOLVE"}}' ) !== null ) {

        throw new RuntimeException( 'Invalid Node.js version diagnostic.' );
    }
    $failure['detail'] = "Required: {\"npm\":\"^11.0.0\"}\nActual: {\"npm\":\"10.0.0\"}";
    $hint = UpdatePlan::engineHint( json_encode( [ 'error' => $failure ] ) );
    if ( !str_contains( $hint, 'npm: running 10.0.0, required ^11.0.0' ) || str_contains( $hint, 'Node.js: running' ) ) {

        throw new RuntimeException( 'Invalid npm version diagnostic.' );
    }
    $before = Inventory::npmByPath( __DIR__ . '/fixture' );
    $after = array_reverse( $before, true );
    $after['node_modules/local/node_modules/@example/ui']['version'] = '2.1.0';
    $after['node_modules/@example/ui']['version'] = '3.0.0';
    $after['node_modules/local']['name'] = 'replacement';
    $after['node_modules/local']['version'] = '9.0.0';
    $locked = UpdatePlan::compareLocks( $before, $after );
    if ( array_column( $locked, 'candidate' ) !== [ null, null, '2.1.0' ]
        || array_column( $locked, 'version' ) !== array_column( $npm, 'version' ) ) {

        throw new RuntimeException( 'Lock comparison must preserve order and match nested installations by path.' );
    }

    $plan = UpdatePlan::npm( $npm, $output );
    if ( $plan[0]['candidate'] !== '3.2.0' || $plan[2]['candidate'] !== null
        || array_key_exists( 'candidate', UpdatePlan::npm( $npm, '{"changed":1}' )[0] ) ) {

        throw new RuntimeException( 'Invalid npm plan.' );
    }
    $rejected = 0;
    foreach ( [
        static fn(): array => Inventory::collect( __DIR__ ),
        static fn(): Reporter => new Reporter( 'http://example.invalid', bin2hex( random_bytes( 32 ) ) ),
        static fn(): Reporter => new Reporter( 'https://example.invalid', '' ),
    ] as $invalid ) {

        try {

            $invalid();
        } catch ( RuntimeException ) {

            $rejected++;
        }
    }

    if ( $rejected !== 3 ) {

        throw new RuntimeException( 'Expected invalid input to be rejected.' );
    }

    $directory = __DIR__ . '/queue-' . bin2hex( random_bytes( 6 ) );
    mkdir( $directory, 0700 );
    try {

        $queue = new ReportQueue( $directory );
        $queue->enqueue();
        $queue->enqueue();
        try {

            $queue->process( static fn() => throw new RuntimeException( 'Offline' ) );
        } catch ( RuntimeException $error ) {

            if ( $error->getMessage() !== 'Offline' ) {

                throw $error;
            }
        }
        $done = static fn() => true;
        if ( !$queue->process( static fn() => $queue->enqueue() ) || !$queue->process( $done ) || $queue->process( $done ) ) {

            throw new RuntimeException( 'Lost or duplicated a pending refresh.' );
        }
    } finally {

        foreach ( glob( $directory . '/*' ) as $file ) {

            unlink( $file );
        }
        rmdir( $directory );
    }
    echo "Inventory checks passed.\n";
