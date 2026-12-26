<?php
declare( strict_types = 1 );

namespace AEWI\SWS {
	class SWSExtension {
		public static bool $sparql = false;
		public static bool $cypher = false;
		public static function getInstance(): self { return new self(); }
		public function getFirstSparqlPlugin(): ?object { return self::$sparql ? new \stdClass() : null; }
		public function getNeo4jPlugin(): ?object { return self::$cypher ? new \stdClass() : null; }
		public static function newSparqlQueryApi(): void {}
		public static function newCypherQueryApi(): void {}
	}
}
namespace MediaWiki {
	class MainConfigNames { public const APIUselessQueryPages = 'APIUselessQueryPages'; public const APIModules = 'APIModules'; }
	class MediaWikiServices {
		public static array $apiModules = [];
		public static array $excluded = [ 'LinkSearch' ];
		public static array $registered = [ 'Wantedcategories', 'Wantedclasses', 'LinkSearch' ];
		public static function getInstance(): self { return new self(); }
		public function getMainConfig(): self { return $this; }
		public function get( string $name ): array { return $name === MainConfigNames::APIModules ? self::$apiModules : self::$excluded; }
		public function getSpecialPageFactory(): self { return $this; }
		public function getNames(): array { return self::$registered; }
	}
}
namespace MediaWiki\SpecialPage {
	class QueryPage {
		public static function getPages(): array {
			return [ [ self::class, 'Wantedcategories' ], [ self::class, 'Wantedclasses' ],
				[ self::class, 'LinkSearch' ], [ self::class, 'UnregisteredReport' ] ];
		}
	}
}
namespace MediaWiki\Registration {
	class ExtensionRegistry {
		public static function getInstance(): self { return new self(); }
		public static bool $bridge = true;
		public static bool $chart = true;
		public function isLoaded( string $name ): bool {
			return match ( $name ) {
				'WikiBaseBridge' => self::$bridge,
				'Chart' => self::$chart,
				default => true
			};
		}
	}
}
namespace AEWI\UserAI {
	class ClassificationReader {
		public static function available(): bool { return true; }
	}
}
namespace {
	require_once __DIR__ . '/../src/ToolCatalog.php';
	use AEWI\SWS\SWSExtension;
	use AEWI\UserAI\ToolCatalog;
	foreach ( [ [false, false], [true, false], [false, true], [true, true] ] as [ $sparql, $cypher ] ) {
		SWSExtension::$sparql = $sparql;
		SWSExtension::$cypher = $cypher;
		$names = array_column( json_decode( ToolCatalog::read( true ) )->tools, 'name' );
		if ( in_array( 'sws-sparql-query', $names, true ) !== $sparql ||
			in_array( 'sws-cypher-query', $names, true ) !== $cypher ||
			!in_array( 'sws-get-query-capabilities', $names, true ) ) {
			throw new RuntimeException( 'Incorrect graph capability filter' );
		}
		echo 'PASS catalog SPARQL=' . (int)$sparql . ' Cypher=' . (int)$cypher . "\n";
	}
	$names = array_column( json_decode( ToolCatalog::read( false ) )->tools, 'name' );
	if ( in_array( 'sws-sparql-query', $names, true ) || in_array( 'sws-cypher-query', $names, true ) ||
		in_array( 'sws-get-query-capabilities', $names, true ) || !in_array( 'get-page-properties', $names, true ) ) {
		throw new RuntimeException( 'Incorrect catalog without SWS' );
	}
	echo "PASS no SWS\n";
	$catalog = json_decode( ToolCatalog::read( false ) )->tools;
	$report = array_values( array_filter( $catalog, static fn ( $tool ) => $tool->name === 'list-maintenance-pages' ) )[0];
	if ( $report->inputSchema->properties->report->enum !== [ 'Wantedcategories', 'Wantedclasses' ] ) {
		throw new RuntimeException( 'Incorrect dynamic maintenance reports' );
	}
	\MediaWiki\MediaWikiServices::$registered = [];
	$names = array_column( json_decode( ToolCatalog::read( false ) )->tools, 'name' );
	if ( in_array( 'list-maintenance-pages', $names, true ) ) {
		throw new RuntimeException( 'Empty maintenance tool must not be offered' );
	}
	echo "PASS dynamic reports and empty configuration\n";
	foreach ( [false,true] as $chart ) {
		\MediaWiki\Registration\ExtensionRegistry::$chart = $chart;
		foreach ( [false,true] as $editor ) {
			$tools = array_column( json_decode( ToolCatalog::read( false, $editor ) )->tools, null, 'name' );
			if ( isset( $tools['get-page-chart-data'] ) !== $chart ) {
				throw new RuntimeException( 'Incorrect Chart availability' );
			}
		}
	}
	echo "PASS Chart independent of editor rights and hidden if absent\n";
	// Test independent installation combinations, API capability and access group.
	foreach ( [false,true] as $sws ) {
		foreach ( [false,true] as $wbb ) {
			foreach ( [false,true] as $api ) {
				\MediaWiki\Registration\ExtensionRegistry::$bridge = $wbb;
				\MediaWiki\MediaWikiServices::$apiModules = $api ? [
					'wbbwikidatastatus' => 'Fixture', 'swsbasedataview' => 'Fixture', 'swsprocessingstatus' => 'Fixture'
				] : [];
				foreach ( [false,true] as $editor ) {
					$tools = array_column( json_decode( ToolCatalog::read( $sws, $editor ) )->tools, null, 'name' );
					if ( isset( $tools['wbb-get-wikidata-status'] ) !== ( $wbb && $api ) ||
						isset( $tools['sws-get-data-view'] ) !== ( $sws && $wbb && $api ) ||
						isset( $tools['sws-get-processing-status'] ) !== ( $sws && $api ) ||
						isset( $tools['order-create'] ) !== $editor ||
						isset( $tools['sws-get-upgrade-status'] ) !== ( $sws && $editor ) ||
						isset( $tools['swsbase-get-data-view'] ) || isset( $tools['swsbase-get-wikidata-status'] ) ) {
						throw new RuntimeException( 'Incorrect independent extension / API / reader access filter' );
					}
					$all = array_column( json_decode( ToolCatalog::read( $sws, $editor, true ) )->tools, null, 'name' );
					if ( isset( $all['wbb-get-wikidata-status'] ) !== ( $wbb && $api ) ||
						isset( $all['sws-get-data-view'] ) !== ( $sws && $wbb && $api ) ||
						$all['order-create']->active !== $editor ||
						isset( $all['sws-get-upgrade-status'] ) !== $sws ||
						( $sws && $all['sws-get-upgrade-status']->active !== $editor ) ||
						( isset( $all['wbb-get-wikidata-status'] ) && ( !$all['wbb-get-wikidata-status']->active ||
							$all['wbb-get-wikidata-status']->area !== 'WBB' || $all['wbb-get-wikidata-status']->requiredGroup !== null ) ) ) {
						throw new RuntimeException( 'Incorrect overview / catalog agreement' );
					}
					echo 'PASS SWS=' . (int)$sws . ' WBB=' . (int)$wbb . ' API=' . (int)$api . ' editor=' . (int)$editor . "\n";
				}
			}
		}
	}
}
