<?php
// Run only on a disposable MediaWiki; creates isolated test pages.
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) { throw new RuntimeException( 'fixture only' ); }
use AEWI\UserAI\NativeTools;
use AEWI\UserAI\ToolCatalog;
use MediaWiki\Context\{RequestContext,DerivativeContext};
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\User\User;
use MediaWiki\MediaWikiServices;
function diagcheck( $condition, string $label ): void {
    if ( !$condition ) { throw new RuntimeException( $label ); }
    echo "PASS $label\n";
}
$ctx = new DerivativeContext( RequestContext::getMain() );
$ctx->setUser( User::newFromName('Admin') );
RequestContext::getMain()->setUser( $ctx->getUser() );
$ctx->setRequest( new DerivativeRequest( $ctx->getRequest(), [], true ) );
$native = new NativeTools( $ctx );
$tag = 'UAI script errors ' . random_int(100000,999999);
$missing = $tag . ' nonexistent module';
$save = static function ( string $name, string $text ) use ($ctx,$native): int {
    $r = $native->api( ['action'=>'edit','title'=>$name,'text'=>$text,'summary'=>'Disposable script diagnostic test',
        'token'=>$ctx->getRequest()->getSession()->getToken()->toString(),'createonly'=>1], true );
    return $r->edit->newrevid;
};
$rev = $save( $tag, '{{#invoke:' . $missing . '|test}}' );
$r = $native->invoke('get-page-script-errors', (object)['title'=>$tag]);
diagcheck($r->status==='ok' && $r->revisionId===$rev && $r->errorCount===1 && $r->complete, 'native existing page reports one actual Scribunto error');
diagcheck(str_contains($r->errors[0]['message'],$missing) && $r->errors[0]['details']!=='', 'native message and details recovered');
$hidden = $tag . ' caught';
$hiddenRev = $save( $hidden, '{{#iferror:{{#invoke:' . $missing . '|test}}|Fallback|OK}}' );
$r = $native->invoke('get-page-script-errors', (object)['title'=>$hidden]);
diagcheck($r->revisionId===$hiddenRev && $r->errorCount===1 && $r->complete, 'native diagnostics retained even when #iferror hides visible error');
$clear = $tag . ' clean';
$rev = $save($clear, 'No script.');
$r = $native->invoke('get-page-script-errors',(object)['title'=>$clear]);
diagcheck($r->revisionId===$rev && $r->errorCount===0 && $r->complete, 'clean page has no script diagnostics');
$r = $native->invoke('get-page-script-errors',(object)['title'=>$tag.' absent']);
diagcheck($r->status==='missing', 'authorized absent page distinguished from empty error list');
try { $native->invoke('get-page-script-errors',(object)['title'=>$tag,'text'=>'{{#invoke:Arbitrary|code}}']); throw new LogicException('arbitrary text accepted'); }
catch (InvalidArgumentException $expected) { diagcheck(true,'arbitrary code arguments rejected'); }
$fake = (object)['ScribuntoErrors'=>(object)['12345678'=>true,'deadbeef'=>true], 'ScribuntoErrors-12345678'=>'<p>Lua &lt;error&gt;</p><p>Stack trace:</p><ol><li>Module:Example:10</li><li>Module:Caller:2</li></ol>', 'unrelated'=>'must never expose'];
$r=NativeTools::scriptDiagnostics($fake);
diagcheck($r['errorCount']===2 && !$r['complete'] && $r['errors'][0]['id']==='12345678' && $r['errors'][0]['message']==='Lua <error>' && str_contains($r['errors'][0]['details'],"Module:Example:10\nModule:Caller:2") && $r['errors'][1]['status']==='details-unavailable' && !str_contains(json_encode($r),'unrelated'),'trace preserved, missing diagnostics explicit, unrelated config excluded');
$fake=(object)['ScribuntoErrors'=>['abcdef01'],'ScribuntoErrors-abcdef01'=>'<p>'.str_repeat('ä',3000).'</p>'];
$r=NativeTools::scriptDiagnostics($fake);
diagcheck(!$r['complete'] && $r['errors'][0]['truncated'] && strlen($r['errors'][0]['message'])<=2000 && preg_match('//u',$r['errors'][0]['message'])===1,'bounded UTF-8 output indicates truncation');
$catalog=json_decode(ToolCatalog::read(true,false));
$t=array_values(array_filter($catalog->tools,fn($t)=>$t->name==='get-page-script-errors'))[0]??null;
diagcheck($t && $t->access==='read' && $t->requiresExtension==='Scribunto','tool available to authenticated readers when Scribunto loaded');
