<?php
declare( strict_types = 1 );
require_once __DIR__ . '/../src/NativeTools.php';
use AEWI\UserAI\NativeTools;
function checkChart( $condition, string $label ): void {
	if ( !$condition ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
function chartHtml( string $payload, string $marker = 'data-mw-chart' ): string {
	return '<wiki-chart '.$marker.'="'.htmlspecialchars($payload, ENT_QUOTES | ENT_HTML5, 'UTF-8').'"><svg></svg></wiki-chart>';
}
$payload = '{"version":1,"spec":{"xAxis":{"type":"category","data":["2021","2022"]},"yAxis":{"type":"value"},"series":[{"type":"bar","name":"ÖDP & Köln","data":[0,null]}]}}';
$chart = chartHtml($payload);
$old = '<wiki-chart data-mw-chart="true" data-chart="'.htmlspecialchars($payload,ENT_QUOTES|ENT_HTML5,'UTF-8').'"></wiki-chart>';
$legacy = '<wiki-chart data-mw="{}" data-chart="'.htmlspecialchars($payload,ENT_QUOTES|ENT_HTML5,'UTF-8').'"></wiki-chart>';
$r = NativeTools::chartDiagnostics((object)['text'=>(object)['*'=>'<div data-mw-chart="unrelated">Secret outside chart</div>'.$chart.$old.$legacy]]);
checkChart($r['complete'] && $r['chartCount']===3, 'modern and both legacy formats in document order');
checkChart($r['charts'][0]['data']->spec->series[0]->data===[0,null] && $r['charts'][0]['data']->spec->series[0]->name==='ÖDP & Köln','zero, missing and Unicode values preserved');
checkChart($r['charts'][1]['attribute']==='data-chart' && $r['charts'][2]['attribute']==='data-chart','bootstrap fallback precedence');
checkChart(!str_contains(json_encode($r),'Secret outside chart') && !str_contains(json_encode($r),'<svg'),'no unrelated HTML or SVG');
$r=NativeTools::chartDiagnostics((object)['text'=>$chart.$old],0,1);
checkChart(!$r['complete']&&$r['nextOffset']===1&&$r['charts'][0]['index']===0,'pagination');
$r=NativeTools::chartDiagnostics((object)['text'=>$chart.$old],1,1);
checkChart(!$r['complete']&&$r['nextOffset']===null&&$r['charts'][0]['index']===1,'last page');
$r=NativeTools::chartDiagnostics((object)['text'=>chartHtml('invalid').chartHtml('{}').'<wiki-chart data-mw-chart="true"></wiki-chart><wiki-chart data-chart="{}"></wiki-chart>']);
checkChart(!$r['complete']&&array_column($r['charts'],'status')===['invalid-json','unrecognized-payload','payload-missing','unrecognized-chart-marker'],'invalid and missing distinguished');
$r=NativeTools::chartDiagnostics((object)['text'=>'<p>nothing</p>']);
checkChart($r['complete']&&$r['chartCount']===0&&$r['charts']===[],'empty page');
$r=NativeTools::chartDiagnostics((object)[]);
checkChart(!$r['complete']&&$r['chartCount']===null,'unavailable HTML');
$r=NativeTools::chartDiagnostics((object)['text'=>chartHtml(str_repeat('x',180001))]);
checkChart(!$r['complete']&&$r['charts'][0]['status']==='payload-too-large'&&!isset($r['charts'][0]['data']),'oversized payload not silently truncated');
$large=chartHtml(json_encode(['spec'=>['series'=>[['data'=>[str_repeat('a',110000)]]]]]));
$r=NativeTools::chartDiagnostics((object)['text'=>$large.$large]);
checkChart(!$r['complete']&&$r['nextOffset']===1&&count($r['charts'])===1,'response budget continuation');
$r=NativeTools::chartDiagnostics((object)['text'=>chartHtml('{"spec":{"series":[{"data":[1e999]}]}}')]);
checkChart(!$r['complete']&&$r['charts'][0]['status']==='unserializable-payload','nonfinite JSON value cannot break response');
