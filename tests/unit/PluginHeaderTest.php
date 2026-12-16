<?php
/**
 * The version is written in the plugin header and the constant; they must agree.
 * The readme's Stable tag is the release WordPress.org serves: it is never newer
 * than the code, and is raised to the version on release day.
 *
 * @package SAMOMIND
 */

class PluginHeaderTest extends SAMOMIND_TestCase {

	public function test_header_version_matches_constant_and_the_stable_tag_is_not_newer() {
		$main   = file_get_contents( SAMOMIND_PLUGIN_DIR . 'samomind-ai-assistant.php' );
		$readme = file_get_contents( SAMOMIND_PLUGIN_DIR . 'readme.txt' );

		$this->assertMatchesRegularExpression( '/^ \* Version:\s+' . preg_quote( SAMOMIND_VERSION, '/' ) . '$/m', $main );
		$this->assertStringContainsString( "define( 'SAMOMIND_VERSION', '" . SAMOMIND_VERSION . "' );", $main );
		$this->assertSame( 1, preg_match( '/^Stable tag: (\d+\.\d+\.\d+)$/m', $readme, $stable ) );
		$this->assertLessThanOrEqual( 0, version_compare( $stable[1], SAMOMIND_VERSION ), 'The Stable tag is never newer than the code.' );
	}

	public function test_header_declares_minimum_versions_and_licence() {
		$main = file_get_contents( SAMOMIND_PLUGIN_DIR . 'samomind-ai-assistant.php' );

		$this->assertMatchesRegularExpression( '/^ \* Requires at least: 6\.4$/m', $main );
		$this->assertMatchesRegularExpression( '/^ \* Requires PHP:\s+7\.4$/m', $main );
		$this->assertMatchesRegularExpression( '/^ \* License:\s+GPL-2\.0-or-later$/m', $main );
	}
}
