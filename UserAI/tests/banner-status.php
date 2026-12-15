<?php

declare( strict_types = 1 );

namespace MediaWiki\Session { class CookieSessionProvider {} }
namespace MediaWiki\Html {
	class Html {
		public static function element( $tag, $attrs, $text ) {
			return self::rawElement( $tag, $attrs, htmlspecialchars( $text ) );
		}
		public static function rawElement( $tag, $attrs, $html ) {
			$attributes = '';
			foreach ( $attrs as $name => $value ) {
				$attributes .= ' ' . $name . '="' . htmlspecialchars( (string)$value ) . '"';
			}
			return "<$tag$attributes>$html</$tag>";
		}
	}
}
namespace MediaWiki\SpecialPage {
	class SpecialPage {
		public static function getTitleFor( $name, $id ) {
			return new class( "/$name/$id" ) {
				public function __construct( private string $url ) {}
				public function getLocalURL(): string { return $this->url; }
			};
		}
	}
}
namespace MediaWiki\Skin {
	class Skin {
		private array $messages;
		public function __construct() {
			$this->messages = json_decode( file_get_contents( __DIR__ . '/../i18n/de.json' ), true, 512, JSON_THROW_ON_ERROR );
		}
		public function getRequest() { return $this; }
		public function getConfig() { return $this; }
		public function getOutput() { return $this; }
		public function getUser() { return $this; }
		public function getLanguage() { return $this; }
		public function getSession() { return $this; }
		public function getProvider() { return new \MediaWiki\Session\CookieSessionProvider(); }
		public function getHeader( $name ) { return false; }
		public function getId() { return 1; }
		public function get( $key ) { return $key === 'UserAIAssistants' ? [ 1 => 7 ] : true; }
		public function addModules( $module ) {}
		public function disableClientCache() {}
		public function setCdnMaxage( $age ) {}
		public function userTimeAndDate( $timestamp, $user ) { return (string)$timestamp; }
		public function msg( $key, ...$args ) {
			$text = $this->messages[$key];
			foreach ( $args as $index => $value ) {
				$text = str_replace( '$' . ( $index + 1 ), $value, $text );
			}
			return new class( $text ) {
				public function __construct( private string $value ) {}
				public function text(): string { return $this->value; }
			};
		}
	}
}
namespace AEWI\UserAI {
	class ConnectionGate {
		public static object $fixture;
		public static function owner( $config, $actor ) { return 1; }
		public static function store() { return self::$fixture; }
		public static function reviews() { return self::$fixture; }
	}
	function wfTimestamp( $format, $timestamp ) { return $timestamp; }
}
namespace {
	use AEWI\UserAI\ConnectionGate;
	use AEWI\UserAI\ConnectionHooks;
	use MediaWiki\Skin\Skin;

	require __DIR__ . '/../src/ConnectionHooks.php';
	require __DIR__ . '/../src/ConnectionStore.php';
	define( 'TS_MW', 0 );
	set_error_handler( static function ( int $level, string $message, string $file, int $line ): never {
		throw new ErrorException( $message, 0, $level, $file, $line );
	} );

	final class BannerFixture {
		public ?object $progress = null;
		public array $reviews = [];
		public ?object $approvedDraft = null;
		public ?object $approvedWrite = null;
		public function findPending( $owner, $actor ) { return null; }
		public function getProgress( $owner, $actor ) { return $this->progress; }
		public function active( $owner, $actor, $task ) { return null; }
		public function find( $id ) {
			foreach ( [ $this->approvedDraft, $this->approvedWrite ] as $review ) {
				if ( $review?->uaior_id === $id ) {
					return $review;
				}
			}
			return null;
		}
		public bool $confirmedReport = false;
		public function hasConfirmedReport( $owner, $actor, $task ) { return $this->confirmedReport; }
		public function pending( $owner, $actor, $task = null ) {
			foreach ( $this->reviews as $review ) {
				if ( $task === null || $review->uaior_task === $task ) {
					return $review;
				}
			}
			return null;
		}
	}
	function review( string $task, string $phase, string $id ): object {
		return (object)[
			'uaior_task' => $task, 'uaior_status' => 'pending', 'uaior_phase' => $phase, 'uaior_id' => $id,
		];
	}
	function renderBanner(): string {
		$html = '';
		ConnectionHooks::onSiteNoticeAfter( $html, new Skin() );
		return $html;
	}
	function checkBanner( string $html, array $visible, array $hidden = [] ): void {
		foreach ( $visible as $text ) {
			if ( !str_contains( $html, $text ) ) {
				throw new RuntimeException( "Missing from banner: $text" );
			}
		}
		foreach ( $hidden as $text ) {
			if ( str_contains( $html, $text ) ) {
				throw new RuntimeException( "Unexpected banner text: $text" );
			}
		}
	}

	$fixture = ConnectionGate::$fixture = new BannerFixture();
	$task = 'Sophos · Auftrag 53';
	$fixture->progress = (object)[
		'uaip_task' => $task, 'uaip_status' => 'running',
		'uaip_summary' => 'Seiten und Daten werden ermittelt und geprüft.',
		'uaip_updated' => time() - 61, 'uaip_read_notice' => 'Leseanfrage',
		'uaip_write_notice' => null,
	];
	checkBanner( renderBanner(), [ 'Läuft', 'kein neuer Fortschrittsstand', 'Leseanfrage' ], [ 'KI-App', 'Schreibfreigabe ausstehend' ] );
	$fixture->progress->uaip_status = 'decision';
	$fixture->progress->uaip_summary = 'Die konkreten Änderungen liegen im Wiki zur Freigabe vor.';
	$fixture->reviews = [ review( $task, 'fields', 'fields-53' ) ];
	checkBanner( renderBanner(), [ 'Schreibfreigabe ausstehend', 'fields-53' ], [ 'Entscheidung in der KI-App', 'Leseanfrage' ] );
	$fixture->reviews = [ review( 'Sophos · Auftrag 54', 'fields', 'fields-54' ) ];
	checkBanner( renderBanner(), [ 'Auftrag 53 · Freigabestand', 'Auftrag 54' ], [ 'Auftrag 53 · Schreibfreigabe ausstehend', $fixture->progress->uaip_summary ] );
	$fixture->reviews[] = review( $task, 'report', 'report-53' );
	checkBanner( renderBanner(), [ 'Auftrag 53 · Abgeschlossen', 'Abschlussbericht prüfen', 'report-53' ],
		[ 'Schreibfreigabe ausstehend', 'fields-54', 'Konkrete Änderungen', $fixture->progress->uaip_summary ] );
	$fixture->progress->uaip_status = 'completed';
	$fixture->progress->uaip_summary = 'Keine Seitenabbrüche.';
	checkBanner( renderBanner(), [ 'Auftrag 53 · Abgeschlossen', 'Keine Seitenabbrüche.', 'report-53' ] );
	$fixture->progress = null;
	$fixture->reviews = [ review( 'Sophos · Auftrag 54', 'draft', 'draft-54' ) ];
	checkBanner( renderBanner(), [ 'Auftrag 54', 'draft-54' ], [ 'Auftrag 53', 'Abschlussbericht prüfen' ] );
	$fixture->reviews = [];
	$fixture->approvedDraft = review( $task, 'draft', 'draft-53' );
	$fixture->approvedDraft->uaior_status = 'approved';
	$fixture->approvedDraft->uaior_owner = 1;
	$fixture->approvedDraft->uaior_actor = 7;
	checkBanner( renderBanner(), [], [ 'Auftrag 53', 'draft-53' ] );
	$fixture->progress = (object)[
		'uaip_task' => 'Sophos · Auftrag 54', 'uaip_status' => 'completed',
		'uaip_summary' => 'Ein vollständiger Abschlussbericht.',
		'uaip_updated' => time(), 'uaip_read_notice' => null, 'uaip_write_notice' => null,
	];
	checkBanner( renderBanner(), [ 'Auftrag 54 · Abgeschlossen' ], [ 'Auftrag 53', 'draft-53' ] );
	$fixture->confirmedReport = true;
	checkBanner( renderBanner(), [], [ 'Auftrag 54 · Abgeschlossen' ] );
	$fixture->confirmedReport = false;
	$fixture->progress->uaip_task = $task;
	$fixture->progress->uaip_status = 'draft';
	$fixture->progress->uaip_report_token = 'draft-53';
	$fixture->progress->uaip_summary = 'Der Auftragsentwurf liegt im Wiki zur Freigabe vor.';
	checkBanner( renderBanner(), [ 'Auftrag 53 · Freigegeben', 'Entwurf ist im Wiki freigegeben', 'draft-53' ], [ 'Läuft' ] );

	$fixture->progress = (object)[
		'uaip_task' => $task, 'uaip_status' => 'approved',
		'uaip_summary' => 'Entwurf freigegeben. Die Bearbeitung hat noch nicht begonnen.',
		'uaip_updated' => time(), 'uaip_read_notice' => null, 'uaip_write_notice' => null,
	];
	checkBanner( renderBanner(), [ 'Bearbeitung hat noch nicht begonnen' ], [ 'ersten Rechercheaufruf', 'Läuft' ] );
	$fixture->progress->uaip_updated -= 61;
	checkBanner( renderBanner(), [ 'auf den ersten Rechercheaufruf' ], [ 'Läuft' ] );

	$fixture->progress->uaip_status = 'fields';
	$fixture->progress->uaip_report_token = 'fields-53';
	$fixture->approvedWrite = review( $task, 'fields', 'fields-53' );
	$fixture->approvedWrite->uaior_status = 'approved';
	$fixture->approvedWrite->uaior_owner = 1;
	$fixture->approvedWrite->uaior_actor = 7;
	checkBanner( renderBanner(), [ 'Änderungen sind im Wiki freigegeben' ], [ 'Läuft' ] );
	$fixture->progress->uaip_report_token = 'next-fields-53';
	checkBanner( renderBanner(), [ 'Freigabestand' ], [ 'Änderungen sind im Wiki freigegeben' ] );

	$fixture->progress->uaip_status = 'approved';
	$fixture->progress->uaip_summary = 'Schreibfreigabe erteilt. Die Speicherung hat noch nicht begonnen.';
	checkBanner( renderBanner(), [ 'auf den ersten Schreibvorgang' ], [ 'Läuft', 'ersten Rechercheaufruf' ] );
	$fixture->progress->uaip_status = 'stopped';
	$fixture->progress->uaip_summary = 'Auftrag angehalten.';
	checkBanner( renderBanner(), [ 'Auftrag angehalten' ], [ 'ersten Schreibvorgang', 'ersten Rechercheaufruf' ] );
	echo "Banner status checks passed.\n";
}
