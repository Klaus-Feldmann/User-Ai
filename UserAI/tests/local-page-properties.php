<?php
/** Run ONLY in a disposable initialized UAI test wiki with the UAI05-Fixture page. */
use AEWI\UserAI\NativeTools;
use MediaWiki\MediaWikiServices;
$db=MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
$u=\MediaWiki\User\User::newFromName('Admin');
$c=new \MediaWiki\Context\DerivativeContext(\MediaWiki\Context\RequestContext::getMain());
$c->setUser($u);$c->setRequest(new \MediaWiki\Request\DerivativeRequest($c->getRequest(),[],true));
$n=new NativeTools($c);
$p=$n->invoke('get-page',(object)['title'=>'UAI05-Fixture']);
$db->newInsertQueryBuilder()->insertInto('page_props')->ignore()->rows([
 ['pp_page'=>$p->pageid,'pp_propname'=>'templatedata','pp_value'=>gzencode('{"params":{}}')],
 ['pp_page'=>$p->pageid,'pp_propname'=>'uai-test-binary','pp_value'=>"\x00\xff"],
 ['pp_page'=>$p->pageid,'pp_propname'=>'uai-test-text','pp_value'=>'Grüße α'],
])->caller(__FILE__)->execute();
$r=$n->invoke('get-page-properties',(object)['pageId'=>$p->pageid]);
echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n";
if (isset($r->pageprops->templatedata) || isset($r->pageprops->{'uai-test-binary'}) ||
 $r->pageprops->{'uai-test-text'}!=='Grüße α' || count($r->omittedPageProperties)!==2) {throw new RuntimeException('Unexpected API result');}
$r=$n->invoke('get-page-properties',(object)['pageId'=>$p->pageid,'propertyNames'=>['uai-test-text']]);
if (isset($r->omittedPageProperties)||$r->pageprops->{'uai-test-text'}!=='Grüße α') {throw new RuntimeException('Exact filter failed');}
echo "PASS native MediaWiki pageprops binary and exact filter\n";
