<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\QueryPage;

final class ToolCatalog {

	/** Use native query-page names, actual special-page registrations and API exclusions. */
	public static function configureMaintenanceReport( object $tool ): bool {
		if ( $tool->name !== 'list-maintenance-pages' ) {
			return true;
		}
		$services = MediaWikiServices::getInstance();
		$names = array_values( array_unique( array_intersect(
			array_diff(
				array_column( QueryPage::getPages(), 1 ),
				$services->getMainConfig()->get( MainConfigNames::APIUselessQueryPages )
			),
			$services->getSpecialPageFactory()->getNames()
		) ) );
		sort( $names, SORT_STRING );
		$tool->inputSchema->properties->report->enum = $names;
		return (bool)$names;
	}

	/** Configuration only: do not contact the graph store while building the catalog. */
	public static function backendConfigured( string $backend ): bool {
		$getter = [ 'sparql' => 'getFirstSparqlPlugin', 'cypher' => 'getNeo4jPlugin' ][$backend] ?? null;
		if ( !$getter || !method_exists( \AEWI\SWS\SWSExtension::class, $getter ) ) {
			return false;
		}
		return \AEWI\SWS\SWSExtension::getInstance()->$getter() !== null;
	}

	public static function read( bool $hasSws, bool $canManage = true, bool $includeInactive = false ): string {
		$source = file_get_contents( dirname( __DIR__ ) . '/catalog/v1.json' );
		if ( $source === false ) {
			throw new \RuntimeException( 'User AI catalog is missing.' );
		}
		$catalog = json_decode( $source, false, 512, JSON_THROW_ON_ERROR );
		$catalog->tools = array_values( array_filter(
			$catalog->tools,
			static fn ( object $tool ): bool => ( $canManage || $includeInactive || $tool->access !== 'editor' ) && ( $hasSws || !( $tool->requiresSws ?? false ) ) &&
				( $tool->name !== 'order-submit-rpl' || RplIntegration::available() ) &&
				( $tool->name !== 'rpl-get-plan-status' || RplIntegration::statusAvailable() ) &&
				( $tool->name !== 'pprobe-get-configuration' || ParserProbeConfigurationReader::available() ) &&
				( $tool->name !== 'pprobe-get-page-tests' || class_exists( \MediaWiki\Extension\ParserProbe\ProbeResults::class ) ) &&
				( !isset( $tool->requiresExtension ) || \MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded( $tool->requiresExtension ) ) &&
				( !isset( $tool->requiresApiModule ) || array_key_exists( $tool->requiresApiModule,
					MediaWikiServices::getInstance()->getMainConfig()->get( MainConfigNames::APIModules ) ) ) &&
				( !( $tool->requiresClassifications ?? false ) || ClassificationReader::available() ) &&
				( !isset( $tool->requiresSwsFactory ) ||
					method_exists( \AEWI\SWS\SWSExtension::class, $tool->requiresSwsFactory ) ) &&
				( !isset( $tool->requiresBackend ) || ( $hasSws && self::backendConfigured( $tool->requiresBackend ) ) ) &&
				self::configureMaintenanceReport( $tool )
		) );
		// New RPL family scopes are offered only by a compatible installed RPL.
		if ( method_exists( \AEWI\RefreshPageLinks\Selection::class, 'familyScope' ) ) {
			foreach ( $catalog->tools as $tool ) {
				if ( $tool->name === 'order-submit-rpl' ) {
					array_push( $tool->inputSchema->properties->scope->enum, 'family-dependencies', 'family-dependencies-recursive' );
					$tool->description .= ' With RPL 0.6.3, family-dependencies and family-dependencies-recursive select the current page, existing subpages and their recorded reverse dependencies (optional further levels). All source revisions are frozen; dependents first, subpages next, primary source last. Filters apply to dependents only.';
				}
			}
		}
		if ( !method_exists( \AEWI\SWS\Application\Queries\GetSchemaTable\SchemaTableOptions::class, 'setColumnFilters' ) ) {
			foreach ( $catalog->tools as $tool ) {
				if ( $tool->name === 'sws-read-table' ) {
					unset( $tool->inputSchema->properties->columnFilters );
					$tool->calls = array_values( array_filter( $tool->calls, static fn ( object $call ): bool =>
						( $call->when->argument ?? null ) !== 'columnFilters'
					) );
				}
			}
		}
		if ( $includeInactive ) {
			foreach ( $catalog->tools as $tool ) {
				$tool->active = $canManage || $tool->access !== 'editor';
				$tool->requiredGroup = $tool->access === 'editor' ? 'uai-editor' : null;
			}
		}
		return json_encode( $catalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
