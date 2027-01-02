<?php
// Run only on a disposable wiki with a publicly configured Commons tabular model.
if ( !defined('MEDIAWIKI') || !getenv('UAI_DISPOSABLE_FIXTURE') ) { throw new RuntimeException('fixture only'); }
use AEWI\UserAI\NativeTools;
use MediaWiki\Context\{RequestContext,DerivativeContext};
use MediaWiki\Extension\JsonConfig\{JCSingleton,JCTabularContent};
use MediaWiki\Title\Title;
use MediaWiki\User\User;
$ctx=new DerivativeContext(RequestContext::getMain());
$ctx->setUser(User::newFromName('Admin'));
RequestContext::getMain()->setUser($ctx->getUser());
$native=new NativeTools($ctx);
$title='Data:UAI remote cached fixture '.random_int(100000,999999).'.tab';
$jct=JCSingleton::parseTitle(Title::newFromText($title));
$config=$jct->getConfig();
if ($config->store || $config->remote->url!=='https://commons.wikimedia.org/w/api.php') { throw new RuntimeException('public Commons fixture configuration required'); }
// Seed only request-local native cache with an invented table. No network request.
JCSingleton::getContentFromLocalCache($jct);
$content=new JCTabularContent('{"license":"CC0-1.0","schema":{"fields":[{"name":"name","type":"string"},{"name":"required","type":"boolean"}]},"data":[["a",true],["b",false]]}','Tabular.JsonConfig',false);
JCSingleton::$mapCacheLru[NS_DATA]->set($jct->getDBkey(),$content);
$args=(object)['title'=>$title,'probe'=>true,'includeData'=>true];
$r=$native->invoke('get-jsonconfig-status',$args);
$data=json_decode(json_encode($r,JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR);
if ($r['localPageStatus']!=='missing' || $r['dataStatus']!=='ok' || $data['data']['data']!==[['a',true],['b',false]]) {
	throw new RuntimeException('public remote cache data not recovered');
}
echo "PASS anonymous Commons native cached payload recovered without local page\n";
// Even an existing cached result must be withheld for a disallowed remote source.
$config->remote->username='fixture-private-user';
$r=$native->invoke('get-jsonconfig-status',$args);
if ($r['dataStatus']!=='probe-not-permitted-for-configured-source' || isset($r['data']) || isset($r['rawData'])) {
	throw new RuntimeException('privileged remote data exposed');
}
echo "PASS configured remote credentials block cached payload\n";
$config->remote->username='';
$config->remote->url='https://example.invalid/w/api.php';
$r=$native->invoke('get-jsonconfig-status',$args);
if ($r['dataStatus']!=='probe-not-permitted-for-configured-source' || isset($r['data']) || isset($r['rawData'])) {
	throw new RuntimeException('other remote data exposed');
}
echo "PASS other remote endpoint blocked even with cached data\n";
