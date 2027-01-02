<?php
declare(strict_types=1);
use AEWI\UserAI\AccessPolicy;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Context\{RequestContext,DerivativeContext};
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\MediaWikiServices;
use MediaWiki\User\User;
if (!getenv('UAI_DISPOSABLE_FIXTURE')) throw new RuntimeException('fixture only');
function stopCheck(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function stopApi(array $params): array {
 $ctx=new DerivativeContext(RequestContext::getMain());
 $ctx->setRequest(new DerivativeRequest($ctx->getRequest(),$params+['errorformat'=>'plaintext'],true));
 $api=new ApiMain($ctx,true,true);
 try{$api->execute();}catch(ApiUsageException $e){return ['errors'=>$api->getErrorFormatter()->arrayFromStatus($e->getStatusValue(),'error','plaintext')];}
 return json_decode(json_encode($api->getResult()->getResultData(null,['Types'=>['AssocAsObject'=>true],'Strip'=>'all'])),true);
}
function stopNative(string $name,array $args):array{return stopApi(['action'=>'userai','operation'=>'native-tool','toolname'=>$name,'toolargs'=>json_encode((object)$args)]);}
RequestContext::getMain()->setUser(User::newFromName('Admin'));
$context=stopApi(['action'=>'userai','operation'=>'context'])['userai'];
stopCheck($context['failurePolicy']===AccessPolicy::stopPolicy(),'context carries machine-readable stop policy');
stopCheck(str_contains(AccessPolicy::forExternalResearch(true),'Never use them as a substitute'),'external research cannot override stop');
$missing=stopNative('fixture-missing-tool',[]);
echo json_encode($missing,JSON_UNESCAPED_UNICODE)."\n";
stopCheck(($missing['errors'][0]['code']??null)==='userai-tool-unavailable','missing tool has own code');
$full=stopNative('get-category-members',['category'=>'Kategorie:Wikipedia:UAI fixture does not exist']);
$bare=stopNative('get-category-members',['category'=>'Wikipedia:UAI fixture does not exist']);
stopCheck(isset($full['userai']['data'])&&$full===$bare,'category namespace prefix and embedded Wikipedia prefix produce same result');
$hook=MediaWikiServices::getInstance()->getHookContainer()->scopedRegister('ApiCheckCanExecute',static function($module,$user,&$message){
 if($module instanceof \MediaWiki\Api\ApiQuery){$message=\MediaWiki\Api\ApiMessage::create(['apierror-unknownerror','native fixture'],'uai-fixture-native-error');return false;}return true;
});
$error=stopNative('get-category-members',['category'=>'Kategorie:Wikipedia:UAI fixture']);
echo json_encode($error,JSON_UNESCAPED_UNICODE)."\n";
stopCheck(($error['errors'][0]['code']??null)==='userai-native-error','category native error no longer masked');
stopCheck(str_contains(json_encode($error),'uai-fixture-native-error')&&str_contains(json_encode($error),'uaiStop'),'native error diagnostics and stop envelope');
