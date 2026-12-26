<?php
require __DIR__ . '/local-order-package.php';
$r = $e->invoke( 'order-create', (object)[ 'draft' => 'Disposable 100-page package' ] );
$id = $r['orderId'];
pkgApprove( $store, $r );
$r = $e->invoke( 'order-submit', (object)[ 'orderId' => $id, 'changes' => array_map(
	fn ($n) => (object)[ 'action' => 'create', 'title' => $prefix . 'bulk-' . $n, 'source' => 'Bulk fixture', 'summary' => 'Disposable fixture' ],
	range(1,100) ) ] );
pkgApprove( $store, $r );
$lb->commitPrimaryChanges( __METHOD__ );
$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => 0, 'limit' => 100 ] );
echo 'PACKAGE100 ' . json_encode( array_intersect_key( $p, array_flip( [ 'state','next','planned','confirmedTotal','processedInPackage','elapsedMs' ] ) ) ) . "\n";
pkgcheck( $p['processedInPackage'] > 0 && $p['processedInPackage'] <= 100 && $p['next'] === $p['confirmedTotal'], '100-operation ceiling and time-bounded progress' );
while ( $p['state'] === 'ready' ) {
	$p = $e->invoke( 'order-run-package', (object)[ 'orderId' => $id, 'expectedNext' => $p['next'], 'limit' => 100 ] );
	echo 'NEXT ' . json_encode( array_intersect_key( $p, array_flip( [ 'state','next','planned','confirmedTotal','processedInPackage','elapsedMs' ] ) ) ) . "\n";
}
pkgcheck( $p['state'] === 'report' && $p['confirmedTotal'] === 100, '100 pages completed through bounded packages' );
