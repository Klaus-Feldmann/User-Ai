<?php
use AEWI\UserAI\{OrderAccess,ToolCatalog,NativeTools,OrderControl,OrderLogReader,OrderEngine,OrderReviewStore,ConnectionStore};
use MediaWiki\MediaWikiServices;
use MediaWiki\Context\{RequestContext,DerivativeContext};
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Api\{ApiMain,ApiUsageException};
use MediaWiki\User\User;
if (!getenv('UAI_DISPOSABLE_FIXTURE')) throw new RuntimeException('fixture only');
$svc=MediaWikiServices::getInstance();
$db=$svc->getConnectionProvider()->getPrimaryDatabase();
$admin=User::newFromName('Admin');
$manager=$svc->getUserGroupManager();
$manager->removeUserFromGroup($admin,'uai-editor');
RequestContext::getMain()->setUser($admin);
function chk($v,$msg){if(!$v)throw new RuntimeException($msg);echo "PASS $msg\n";}
function api060($params){
 $c=new DerivativeContext(RequestContext::getMain());
 $c->setRequest(new DerivativeRequest($c->getRequest(),$params+['errorformat'=>'plaintext'],true));
 $a=new ApiMain($c,true,true);
 try{$a->execute();}catch(ApiUsageException $e){return ['errors'=>$a->getErrorFormatter()->arrayFromStatus($e->getStatusValue(),'error','plaintext')];}
 return json_decode(json_encode($a->getResult()->getResultData(null,['Types'=>['AssocAsObject'=>true],'Strip'=>'all'])),true);
}
function catalog060(){return json_decode(api060(['action'=>'userai','operation'=>'catalog'])['userai']['data'],true)['tools'];}
chk(!OrderAccess::allowed(RequestContext::getMain()->getAuthority()),'without group denied');
$c=catalog060();chk(!in_array('order-create',array_column($c,'name'))&&in_array('get-page',array_column($c,'name')),'reader catalog excludes order tools');
$c=api060(['action'=>'userai','operation'=>'context','toolcatalog'=>1]);$all=json_decode($c['userai']['toolCatalog'],true)['tools'];
$t=array_column($all,null,'name');chk(!$t['order-create']['active']&&$t['order-create']['requiredGroup']==='uai-editor','on demand inactive order tools visible');
$r=api060(['action'=>'userai','operation'=>'native-tool','toolname'=>'get-order-log','toolargs'=>'{}']);
chk(($r['errors'][0]['code']??'')==='userai-editor-required','direct log call denied');
$r=api060(['action'=>'userai','operation'=>'order-tool','toolname'=>'order-create','toolargs'=>'{"draft":"must be denied"}']);
chk(($r['errors'][0]['code']??'')==='userai-editor-required','direct order call denied');
$manager->addUserToGroup($admin,'uai-editor');
$admin=User::newFromId($admin->getId());RequestContext::getMain()->setUser($admin);
chk(OrderAccess::allowed(RequestContext::getMain()->getAuthority()),'with group allowed');
$c=catalog060();chk(in_array('order-create',array_column($c,'name'))&&in_array('order-resume',array_column($c,'name')),'editor catalog includes order tools');
$r=api060(['action'=>'userai','operation'=>'native-tool','toolname'=>'get-order-log','toolargs'=>'{"scope":"all","limit":50}']);
$log=json_decode($r['userai']['data']??'',true);chk(isset($log['orders'])&&count($log['orders'])>0&&count(array_unique(array_column($log['orders'],'assigneeId')))>1,'central log shows multiple accounts');
$sp=new AEWI\UserAI\SpecialUserAITools();$sp->setContext(RequestContext::getMain());$sp->execute(null);
chk(str_contains(RequestContext::getMain()->getOutput()->getHTML(),'order-resume'),'special page renders catalog');
echo "COUNT ".count($c)." installed tools\n";

$manager->removeUserFromGroup($admin,'uai-editor');
$admin=User::newFromId($admin->getId());RequestContext::getMain()->setUser($admin);
chk(!OrderAccess::allowed(RequestContext::getMain()->getAuthority()),'group revocation recognized');
chk(!in_array('order-create',array_column(catalog060(),'name')),'group revocation removes order tool');
$manager->addUserToGroup($admin,'uai-editor');
