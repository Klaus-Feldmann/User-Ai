<?php
if ( !defined( 'MEDIAWIKI' ) || !getenv( 'UAI_DISPOSABLE_FIXTURE' ) ) { throw new RuntimeException( 'fixture only' ); }
use AEWI\UserAI\OrderReviewStore;
use AEWI\UserAI\OrderEvents;
use MediaWiki\MediaWikiServices;
$db=MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
$store=new OrderReviewStore($db);
function notecheck($ok,$label) { if (!$ok) throw new RuntimeException($label); echo "PASS $label\n"; }
$id=sprintf('%s-%s-4%s-8%s-%s',bin2hex(random_bytes(4)),bin2hex(random_bytes(2)),substr(bin2hex(random_bytes(2)),1),substr(bin2hex(random_bytes(2)),1),bin2hex(random_bytes(6)));
$owner=random_int(100000,900000);
$task='Report note fixture '.$id;
$row=$store->create($id,$owner,$owner,$task,'report','Original technical report');
notecheck($row && $row->uaior_note===null,'new note nullable');
notecheck(!$store->saveReportNote($id,hash('sha256',''),'Not yet approved',$owner),'pending report cannot receive post-completion note');
notecheck($store->decide($row,'approved','Original confirmation feedback'),'report confirmed');
$before=$store->find($id,true);
$note="Ergänzung\n".str_repeat('ä',3000);
notecheck($store->saveReportNote($id,hash('sha256',''),$note,$owner),'long UTF-8 note saved');
$after=$store->find($id,true);
notecheck($after->uaior_note===$note && $before->uaior_text===$after->uaior_text && $before->uaior_status===$after->uaior_status && $before->uaior_decided===$after->uaior_decided && $before->uaior_feedback===$after->uaior_feedback,'report and approval unchanged');
notecheck(!$store->saveReportNote($id,hash('sha256',''),'Stale',$owner),'concurrent edit rejected');
notecheck(!$store->saveReportNote($id,hash('sha256',$note),str_repeat('x',32769),$owner),'oversized note rejected');
notecheck($store->saveReportNote($id,hash('sha256',$note),'Revised',$owner),'note remains editable');
notecheck(count(array_filter(OrderEvents::list($db,$task),fn($e)=>$e['action']==='report:note-saved'))===2,'note changes audited');
