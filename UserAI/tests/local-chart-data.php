<?php
// Run only on a disposable wiki with Chart and JsonConfig.
if ( !defined('MEDIAWIKI') || !getenv('UAI_DISPOSABLE_FIXTURE') ) { throw new RuntimeException('fixture only'); }
use AEWI\UserAI\{NativeTools,ToolCatalog};
use MediaWiki\Context\{RequestContext,DerivativeContext};
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\User\User;
use MediaWiki\MediaWikiServices;
use MediaWiki\Status\Status;
use MediaWiki\Extension\Chart\ChartRenderer;

function localChartCheck($condition,string $label): void {
	if(!$condition) throw new RuntimeException($label);
	echo "PASS $label\n";
}
// Native Chart parser and actual JsonConfig content; replace only external renderer for a deterministic offline test.
MediaWikiServices::getInstance()->redefineService('Chart.ChartRenderer',static fn()=>new class extends ChartRenderer {
	public function __construct() {}
	public function renderSVG(stdClass $chartDef,stdClass $tabularData,array $options=[]): Status {
		$data=['version'=>1,'spec'=>['xAxis'=>['type'=>'category','data'=>array_column($tabularData->data,0)],'yAxis'=>['type'=>'value'],
			'series'=>[['type'=>$chartDef->type,'data'=>array_column($tabularData->data,1)]]]];
		return Status::newGood('<wiki-chart class="mw-chart" data-mw-chart="'.htmlspecialchars(json_encode($data),ENT_QUOTES|ENT_HTML5,'UTF-8').'"><svg></svg></wiki-chart>');
	}
});
$ctx=new DerivativeContext(RequestContext::getMain());
$ctx->setUser(User::newFromName('Admin'));
RequestContext::getMain()->setUser($ctx->getUser());
$ctx->setRequest(new DerivativeRequest($ctx->getRequest(),[],true));
$native=new NativeTools($ctx);
$tag='UAI Chart data '.random_int(100000,999999);
$save=static function(string $name,string $text,?string $model=null) use($native,$ctx): int {
	$r=$native->api(['action'=>'edit','title'=>$name,'text'=>$text,'summary'=>'Disposable chart data diagnostic test',
		'token'=>$ctx->getRequest()->getSession()->getToken()->toString(),'createonly'=>1]+($model?['contentmodel'=>$model]:[]),true);
	return $r->edit->newrevid;
};
$save('Data:'.$tag.'.tab','{"license":"CC0-1.0","schema":{"fields":[{"name":"x","type":"number"},{"name":"y","type":"number"}]},"data":[[2021,8072],[2022,7486]]}','Tabular.JsonConfig');
$save('Data:'.$tag.'.chart',json_encode(['license'=>'CC0-1.0','version'=>1,'type'=>'bar','source'=>$tag.'.tab']),'Chart.JsonConfig');
$rev=$save($tag,"{{#chart:$tag.chart}}\n{{#chart:$tag.chart}}");
$r=$native->invoke('get-page-chart-data',(object)['title'=>$tag]);
echo json_encode($r,JSON_UNESCAPED_UNICODE)."\n";
localChartCheck($r['revisionId']===$rev&&$r['complete']&&$r['chartCount']===2,'native saved-page Chart markup with stub renderer');
localChartCheck($r['charts'][0]['data']->spec->series[0]->data===[8072,7486]&&$r['charts'][0]['data']->spec->xAxis->data===[2021,2022],'actual local JsonConfig source through Chart parser');
$r=$native->invoke('get-page-chart-data',(object)['title'=>$tag,'limit'=>1]);
localChartCheck($r['nextOffset']===1&&!$r['complete'],'native pagination');
$r=$native->invoke('get-page-chart-data',(object)['title'=>$tag.' missing']);
localChartCheck($r->status==='missing','missing page distinguished');
$save($tag.' no chart','Plain page');
$r=$native->invoke('get-page-chart-data',(object)['title'=>$tag.' no chart']);
localChartCheck($r['complete']&&$r['chartCount']===0,'native plain page');
$save($tag.' failed',"{{#chart:$tag missing.chart}}");
$r=$native->invoke('get-page-chart-data',(object)['title'=>$tag.' failed']);
localChartCheck($r['chartCount']===0,'failed chart does not masquerade as a valid payload');
$errors=$native->invoke('get-page-parser-errors',(object)['title'=>$tag.' failed']);
localChartCheck($errors['visibleErrorBoxCount']===1,'companion parser diagnostic reports native missing-chart error');
try { $native->invoke('get-page-chart-data',(object)['title'=>$tag,'text'=>'{{#chart:Injected}}']); throw new LogicException('arbitrary text accepted'); }
catch(InvalidArgumentException $expected) { localChartCheck(true,'arbitrary input rejected'); }
$tools=json_decode(ToolCatalog::read(false,false),true)['tools'];
$t=array_column($tools,null,'name')['get-page-chart-data'];
localChartCheck($t['access']==='read'&&$t['requiresExtension']==='Chart'&&$t['annotations']['readOnlyHint'],'reader catalog exposed only with Chart');
