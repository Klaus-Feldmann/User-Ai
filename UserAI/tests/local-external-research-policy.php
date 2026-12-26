<?php
declare(strict_types=1);

use AEWI\UserAI\AccessPolicy;
use MediaWiki\MediaWikiServices;
use MediaWiki\Context\{RequestContext,DerivativeContext};
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Api\ApiMain;
use MediaWiki\User\User;

if (!getenv('UAI_DISPOSABLE_FIXTURE')) {
    throw new RuntimeException('fixture only');
}
function researchCheck(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
function researchApi(array $params): array {
    $ctx = new DerivativeContext(RequestContext::getMain());
    $ctx->setRequest(new DerivativeRequest($ctx->getRequest(), $params+['errorformat'=>'plaintext'], true));
    $api = new ApiMain($ctx,true,true);
    $api->execute();
    return json_decode(json_encode($api->getResult()->getResultData(null,['Types'=>['AssocAsObject'=>true],'Strip'=>'all'])),true)['userai'];
}
RequestContext::getMain()->setUser(User::newFromName('Admin'));
$expected = getenv('UAI_TEST_RESEARCH_DISABLED') !== '1';
$config = MediaWikiServices::getInstance()->getMainConfig();
researchCheck($config->get('UserAIAllowExternalResearch') === $expected, 'config default / explicitly disabled');
$context = researchApi(['action'=>'userai','operation'=>'context']);
researchCheck($context['externalResearchAllowed'] === $expected, 'authenticated context boolean');
researchCheck($context['accessPolicy'] === AccessPolicy::forExternalResearch($expected), 'authenticated context matching policy');
researchCheck(str_contains($context['accessPolicy'],'Access this wiki exclusively through UAI.'), 'wiki access remains exclusive');
researchCheck(str_contains($context['accessPolicy'],'Other access paths to this wiki require separate, explicit supervisor approval'), 'alternative wiki access requires approval');
researchCheck(str_contains($context['accessPolicy'], $expected ? 'permitted without a separate approval' : 'External Internet research is disabled'), 'correct active research rule');
researchCheck(str_contains($context['accessPolicy'],'cannot technically enable or disable independent client tools'), 'client enforcement limitation');
$profile = researchApi(['action'=>'userai','operation'=>'profile-template']);
researchCheck(str_contains($profile['text'],'UAI ist erste Wahl') && !str_contains($profile['text'],'externe Quellen erfordern'), 'bundled profile without obsolete research policy');
foreach (['search','query','overview'] as $topic) {
    $help = researchApi(['action'=>'userai','operation'=>'help','topic'=>$topic]);
    researchCheck(str_contains($help['text'],'externalResearchAllowed') && !str_contains($help['text'],'Other access paths or external sources'), 'help consistent '.$topic);
}
