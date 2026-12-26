<?php
declare( strict_types = 1 );
namespace AEWI\UserAI;

use MediaWiki\Html\Html;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;

final class SpecialUserAITools extends SpecialPage {
	public function __construct() { parent::__construct( 'UserAITools' ); }
	public function execute( $subPage ): void {
		$this->setHeaders();
		$this->requireLogin();
		$this->getOutput()->disableClientCache();
		$this->getOutput()->setCdnMaxage( 0 );
		$authority = $this->getAuthority();
		if ( !$this->getConfig()->get( 'UserAIEnabled' ) || !$authority->isAllowed( 'read' ) ) { return; }
		$de = $this->getLanguage()->getCode() === 'de';
		$catalog = json_decode( ToolCatalog::read( ExtensionRegistry::getInstance()->isLoaded( 'SemanticWikiSchema' ),
			OrderAccess::allowed( $authority ), true ), false, 512, JSON_THROW_ON_ERROR );
		$headers = $de ? [ 'Werkzeug', 'Funktionsbereich', 'Beschreibung', 'Zugang', 'Status' ] :
			[ 'Tool', 'Area', 'Description', 'Access', 'Status' ];
		$table = Html::rawElement( 'tr', [], implode( '', array_map( static fn ( $h ) => Html::element( 'th', [], $h ), $headers ) ) );
		foreach ( $catalog->tools as $t ) {
			$cells = [ $t->name, $t->area, $de ? $t->descriptionDe : $t->description, $t->requiredGroup ?? 'OAuth / UAI',
				$t->active ? ( $de ? 'Aktiv' : 'Active' ) : ( $de ? 'Deaktiviert' : 'Inactive' ) ];
			$table .= Html::rawElement( 'tr', [], implode( '', array_map( static fn ( $v ) => Html::element( 'td', [], $v ), $cells ) ) );
		}
		$this->getOutput()->addHTML( Html::rawElement( 'table', [ 'class' => 'wikitable sortable' ], $table ) );
	}
}
