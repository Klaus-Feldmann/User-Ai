<?php

declare( strict_types = 1 );

namespace Wikimedia\Rdbms {
	interface IDatabase {
		public const ATOMIC_CANCELABLE = "cancelable";
	}
}

namespace {
	use AEWI\UserAI\OrderReviewStore;
	use Wikimedia\Rdbms\IDatabase;

	require __DIR__ . '/../src/OrderReviewStore.php';

	final class ReviewDatabase implements IDatabase {
		public array $rows = [];
		public int $affected = 0;

		public function newSelectQueryBuilder(): ReviewQuery { return new ReviewQuery( $this, 'select' ); }
		public function newUpdateQueryBuilder(): ReviewQuery { return new ReviewQuery( $this, 'update' ); }
		public function newDeleteQueryBuilder(): ReviewQuery { return new ReviewQuery( $this, 'delete' ); }
		public function newInsertQueryBuilder(): ReviewQuery { return new ReviewQuery( $this, 'insert' ); }
		public function affectedRows(): int { return $this->affected; }
		public function doAtomicSection( string $method, callable $work ): mixed { return $work(); }
		public function expr( string $field, string $op, int|string $value ): callable {
			return static fn ( array $row ): bool => match ( $op ) {
				'<=' => $row[$field] <= $value,
				'>' => $row[$field] > $value,
				'!=' => $row[$field] !== $value,
			};
		}
		public function orExpr( array $terms ): callable {
			return static function ( array $row ) use ( $terms ): bool {
				foreach ( $terms as $field => $term ) {
					if ( is_int( $field ) ? $term( $row ) : $row[$field] === $term ) {
						return true;
					}
				}
				return false;
			};
		}
	}

	final class ReviewQuery {
		private array $filters = [];
		private array $values = [];
		private array|string $columns = '*';

		public function __construct( private ReviewDatabase $db, private string $operation ) {
		}
		public function __call( string $name, array $args ): self {
			if ( !in_array( $name, [ 'select', 'from', 'update', 'deleteFrom', 'insertInto', 'ignore', 'caller', 'orderBy', 'limit', 'forUpdate' ], true ) ) {
				throw new LogicException( $name );
			}
			return $this;
		}
		public function select( array|string $columns ): self {
			$this->columns = $columns;
			return $this;
		}
		public function where( array|callable $conditions ): self {
			$this->filters = is_callable( $conditions ) ? [ $conditions ] : $conditions;
			return $this;
		}
		public function andWhere( array|callable $condition ): self {
			$this->filters = array_merge( $this->filters, is_callable( $condition ) ? [ $condition ] : $condition );
			return $this;
		}
		public function set( array $values ): self {
			$this->values = $values;
			return $this;
		}
		public function row( array $values ): self { return $this->set( $values ); }
		private function matches( array $row ): bool {
			foreach ( $this->filters as $field => $value ) {
				if ( is_int( $field ) ? !$value( $row ) :
					!in_array( $row[$field] ?? null, is_array( $value ) ? $value : [ $value ], true )
				) {
					return false;
				}
			}
			return true;
		}
		public function fetchRow(): object|false {
			foreach ( $this->db->rows as $row ) {
				if ( $this->matches( $row ) ) {
					return (object)( $this->columns === '*' ? $row : array_intersect_key( $row, array_flip( $this->columns ) ) );
				}
			}
			return false;
		}
		public function fetchField(): int { return 1; }
		public function execute(): void {
			$this->db->affected = 0;
			if ( $this->operation === 'insert' ) {
				if ( isset( $this->values['uaior_id'] ) ) {
					$this->db->rows[$this->values['uaior_id']] ??= $this->values;
				}
				return;
			}
			foreach ( $this->db->rows as $id => $row ) {
				if ( !$this->matches( $row ) ) {
					continue;
				}
				if ( $this->operation === 'delete' ) {
					unset( $this->db->rows[$id] );
				} else {
					$this->db->rows[$id] = array_replace( $row, $this->values );
				}
				$this->db->affected++;
			}
		}
	}

	function check( bool $ok, string $message ): void {
		if ( !$ok ) {
			throw new RuntimeException( $message );
		}
	}

	$db = new ReviewDatabase();
	$store = new OrderReviewStore( $db );
	$task = 'Auftrag 32';
	$draft = '00000000-0000-4000-8000-000000000001';
	$package = '00000000-0000-4000-8000-000000000002';
	$pending = '00000000-0000-4000-8000-000000000003';
	$report = '00000000-0000-4000-8000-000000000004';
	foreach ( [ $draft => 'draft', $package => 'fields', $pending => 'fields' ] as $id => $phase ) {
		$row = $store->create( $id, 1, 7, $task, $phase, 'Test' );
		if ( $id !== $pending ) {
			check( $store->decide( $row, 'approved', '' ), 'Approval could not be saved.' );
		}
		$db->rows[$id]['uaior_expires'] = time() - 1;
	}
	check( $store->find( $pending ) === null, 'An unanswered request survived its deadline.' );
	$store->create( $report, 1, 7, $task, 'report', 'Abschluss' );
	check( $store->find( $pending ) === null && $store->find( $pending, true )?->uaior_id === $pending,
		'An expired request must survive only as a historical record.' );
	check( $store->active( 1, 7, $task )?->uaior_id === $draft, 'The stop link no longer points at the draft.' );
	check( $store->find( $package )?->uaior_status === 'approved', 'The package did not survive its original deadline.' );
	check( $store->stop( $store->find( $package ) ), 'The package could not be revoked after its original deadline.' );
	$store->closeOrder( 1, 7, $task );
	check( $store->find( $draft )?->uaior_status === 'closed', 'Closing the order did not end its approval.' );
	check( $store->find( $package )?->uaior_status === 'stopped', 'Closing the order overwrote a revocation.' );
	check( $store->find( $report )?->uaior_status === 'pending', 'Closing the order prevented report acknowledgement.' );
	$other = '00000000-0000-4000-8000-000000000005';
	$blocked = $store->create( $other, 1, 7, 'Auftrag 33', 'draft', 'Entwurf' );
	check( $blocked->blockingReview->uaior_id === $report && $store->find( $other ) === null,
		'A second draft was created while the report was open.' );
	check( $store->pending( 1, 7, $task )?->uaior_phase === 'report', 'The banner query omitted the report phase.' );
	check( $store->pending( 1, 7, 'Auftrag 33' ) === null, 'The banner query did not filter by order.' );
	check( $store->pending( 1, 7, 'Auftrag 34' ) === null, 'An unrelated pending review matched the order.' );
	$db->rows[$report]['uaior_expires'] = time() - 1;
	check( $store->find( $report )?->uaior_status === 'pending' && $store->pending( 1, 7 )?->uaior_id === $report,
		'An open report disappeared from the banner after its original deadline.' );
	check( $store->decide( $store->find( $report ), 'approved', '' ), 'An old report cannot be confirmed.' );
	$next = $store->create( $other, 1, 7, 'Auftrag 33', 'draft', 'Entwurf' );
	check( $next->uaior_id === $other && $store->decide( $next, 'approved', '' ),
		'The next draft did not open after confirmation.' );
	$last = '00000000-0000-4000-8000-000000000006';
	$blocked = $store->create( $last, 1, 7, 'Auftrag 34', 'draft', 'Entwurf' );
	check( $blocked->blockingReview->uaior_id === $other && $store->find( $last ) === null,
		'A second draft was created during approved work.' );
	check( $store->blockingReview( 1, 7, $task )?->uaior_id === $other &&
		$store->blockingReview( 1, 7, 'Auftrag 33' ) === null,
		'The active order does not control which task can update the banner.' );
	check( $store->stop( $store->find( $other ) ), 'The active order could not be stopped.' );
	check( $store->create( $last, 1, 7, 'Auftrag 34', 'draft', 'Entwurf' )->uaior_id === $last,
		'Stopping did not release the order slot.' );
	check( $store->find( $report )?->uaior_status === 'approved' &&
		$store->find( $report )?->uaior_text === 'Abschluss', 'The original report was removed or changed.' );
	echo "Order approval lifetime checks passed.\n";
}
