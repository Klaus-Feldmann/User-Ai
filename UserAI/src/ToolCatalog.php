<?php

declare( strict_types = 1 );

namespace AEWI\UserAI;

final class ToolCatalog {

	public static function read( bool $hasSws ): string {
		$source = file_get_contents( dirname( __DIR__ ) . '/catalog/v1.json' );
		if ( $source === false ) {
			throw new \RuntimeException( 'User AI catalog is missing.' );
		}
		$catalog = json_decode( $source, false, 512, JSON_THROW_ON_ERROR );
		$catalog->tools = array_values( array_filter(
			$catalog->tools,
			static fn ( object $tool ): bool => ( $hasSws || !( $tool->requiresSws ?? false ) ) &&
				( !( $tool->requiresClassifications ?? false ) || ClassificationReader::available() ) &&
				( !isset( $tool->requiresSwsFactory ) ||
					method_exists( \AEWI\SWS\SWSExtension::class, $tool->requiresSwsFactory ) )
		) );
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
		return json_encode( $catalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
