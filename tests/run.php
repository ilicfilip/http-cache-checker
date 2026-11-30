<?php
/**
 * Runs tests/fixtures.json against the PHP engine. Usage: php tests/run.php
 * The Worker runs the same file with: node tests/run.mjs
 */

require __DIR__ . '/../src/ResourceType.php';
require __DIR__ . '/../src/HeaderParser.php';
require __DIR__ . '/../src/RuleEngine.php';
require __DIR__ . '/../src/AssetExtractor.php';

use CacheChecker\AssetExtractor;
use CacheChecker\HeaderParser;
use CacheChecker\RuleEngine;

$fixtures = json_decode( file_get_contents( __DIR__ . '/fixtures.json' ), true );
$parser   = new HeaderParser();
$engine   = new RuleEngine();
$failures = [];

foreach ( $fixtures['rules'] as $case ) {
	$parsed = $parser->parse( $case['headers'] );
	if ( isset( $case['cdn_retry'] ) ) {
		$parsed['cdn']['cache_status_retry'] = $case['cdn_retry'];
	}
	$issues = $engine->analyze( $parsed, $case['type'], 'https://example.com/x', $case['fingerprinted'] ?? false, $case['context'] ?? [] );
	$codes  = array_column( $issues, 'level', 'code' );

	foreach ( $case['expect'] ?? [] as $code ) {
		if ( ! isset( $codes[ $code ] ) ) {
			$failures[] = "{$case['name']}: expected {$code}, got [" . implode( ', ', array_keys( $codes ) ) . ']';
		}
	}
	foreach ( $case['forbid'] ?? [] as $code ) {
		if ( isset( $codes[ $code ] ) ) {
			$failures[] = "{$case['name']}: did not expect {$code}";
		}
	}
	foreach ( $case['levels'] ?? [] as $code => $level ) {
		if ( isset( $codes[ $code ] ) && $codes[ $code ] !== $level ) {
			$failures[] = "{$case['name']}: {$code} should be {$level}, is {$codes[ $code ]}";
		}
	}
	if ( ! empty( $case['forbid_any'] ) && $codes ) {
		$failures[] = "{$case['name']}: expected no issues, got [" . implode( ', ', array_keys( $codes ) ) . ']';
	}
}

foreach ( $fixtures['fingerprint'] as $case ) {
	if ( AssetExtractor::is_fingerprinted( $case['url'] ) !== $case['expect'] ) {
		$failures[] = "fingerprint {$case['url']}: expected " . var_export( $case['expect'], true );
	}
}

$total = count( $fixtures['rules'] ) + count( $fixtures['fingerprint'] );
if ( $failures ) {
	echo "PHP: " . count( $failures ) . " failure(s) in {$total} cases\n  " . implode( "\n  ", $failures ) . "\n";
	exit( 1 );
}
echo "PHP: all {$total} cases pass\n";
