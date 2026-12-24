<?php
use W3PIE\RosterCheck\Updater;

return array(
	'reads a release' => function () {
		$asset = 'https://api.github.com/repos/pastorhudson/w3pie-callsigns/releases/assets/123';
		$r     = Updater::parse_release(
			array(
				'tag_name' => '2026.12.24.2',
				'html_url' => 'https://github.com/pastorhudson/w3pie-callsigns/releases/tag/2026.12.24.2',
				'assets'   => array(
					array( 'name' => 'other.zip', 'url' => $asset ),
					array( 'name' => 'w3pie-roster-check-2026.12.24.2.zip', 'url' => $asset ),
				),
			)
		);
		T::same( '2026.12.24.2', $r['version'], 'version' );
		T::same( $asset, $r['package'], 'package' );
		T::same( null, Updater::parse_release( array( 'tag_name' => 'x', 'assets' => array() ) ), 'bad tag' );
		T::same( false, Updater::is_our_asset( 'https://api.github.com/repos/pastorhudson/w3pie-games/releases/assets/1' ), 'other repo' );
	},
);
