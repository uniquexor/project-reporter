<?php
    use Uniquexor\ProjectReporter\Inventory;
    use Uniquexor\ProjectReporter\Reporter;

    require __DIR__ . '/../vendor/autoload.php';

    $inventory = Inventory::collect( __DIR__ . '/fixture' );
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

    echo "Inventory checks passed.\n";
