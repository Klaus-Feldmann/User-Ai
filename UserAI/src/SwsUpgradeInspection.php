<?php

declare(strict_types=1);
namespace AEWI\UserAI;

use MediaWiki\Context\IContextSource;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/** Fixed, read-only SWS/WBB maintenance observations. Not a server upgrade executor. */
final class SwsUpgradeInspection {
    private const TABLE_SUFFIXES = ['entity','sitelink','page','source'];
    private const JOB_TYPES = ['swsWikidataRegistrationRefresh','UnlinkedWikibaseFetch','swsbaseWikidataRefresh','wbbWikidataRefresh','swsSchemaWikitextRefresh'];
    private const MAX_SCHEMA_BYTES = 1000000;

    public function __construct(private readonly IContextSource $context) {}

    public function inspect(int $after, int $limit): array {
        $authority=$this->context->getAuthority();
        if(!ApiUserAI::isAuthorized($this->context->getConfig(),$authority)||!OrderAccess::allowed($authority)) {
            throw new \RuntimeException('Upgrade inspection requires UAI editor access.');
        }
        if($after<0||$limit<1||$limit>50)throw new \InvalidArgumentException('Invalid schema scan bounds.');
        $s=MediaWikiServices::getInstance();$registry=ExtensionRegistry::getInstance();$things=$registry->getAllThings();$versions=[];
        foreach(['SemanticWikiSchema','SchemaBaseBridge','UnlinkedWikibase','WikiBaseBridge','SemanticMediaWiki','WikibaseClient','WikibaseRepository','Class','UserAI'] as $name){
            $loaded=$registry->isLoaded($name);$versions[$name]=['loaded'=>$loaded,'version'=>$loaded?($things[$name]['version']??null):null];
        }
        $db=$s->getConnectionProvider()->getPrimaryDatabase();$tables=[];$conflicts=[];
        foreach(self::TABLE_SUFFIXES as $suffix){
            $old=$db->tableExists('swsbase_wikidata_'.$suffix,__METHOD__);$new=$db->tableExists('wbb_wikidata_'.$suffix,__METHOD__);
            $tables[$suffix]=['legacyBridge'=>$old,'wikiBaseBridge'=>$new];if($old&&$new)$conflicts[]=$suffix;
        }
        // Observe presence only; do not expose page IDs, Q-IDs, raw settings, cache content or table rows.
        $legacyMetadata=$db->newSelectQueryBuilder()->select('pp_page')->from('page_props')->where($db->orExpr([
            'pp_propname'=>'unlinkedwikibase_id',$db->expr('pp_propname','LIKE',new \Wikimedia\Rdbms\LikeValue('unlinkedwikibase_entities_used_',$db->anyString()))
        ]))->caller(__METHOD__)->fetchField()!==false;
        $oldSource=$GLOBALS['wgUnlinkedWikibaseBaseUrl']??'https://www.wikidata.org/wiki/';
        $cacheSelectorConfigured=isset($GLOBALS['wgUnlinkedWikibaseCache'])&&(bool)$GLOBALS['wgUnlinkedWikibaseCache'];
        $jobs=[];$q=$s->getJobQueueGroup();$registered=$q->getQueueTypes();
        foreach(self::JOB_TYPES as $type){
            if(!in_array($type,$registered,true)){$jobs[$type]=['status'=>'not-registered'];continue;}
            try{$queue=$q->get($type);$jobs[$type]=['status'=>'observed','queued'=>$queue->getSize(),'claimed'=>$queue->getAcquiredCount(),
                'delayed'=>$queue->getDelayedCount(),'abandoned'=>$queue->getAbandonedCount()];}
            catch(\Throwable){$jobs[$type]=['status'=>'unavailable'];}
        }
        $rows=$db->newSelectQueryBuilder()->select('page_id')->from('page')->where(['page_namespace'=>\AEWI\SWS\SWSExtension::NS_SCHEMA,'page_is_redirect'=>0])
            ->andWhere($db->expr('page_id','>',$after))->orderBy('page_id')->limit($limit+1)->caller(__METHOD__)->fetchFieldValues();
        $hasMore=count($rows)>$limit;$rows=array_slice($rows,0,$limit);$matches=[];$uninspected=[];$incomplete=false;$inspected=0;
        foreach($rows as $id){
            $id=(int)$id;$after=$id;$title=Title::newFromID($id);
            if(!$title||!$authority->authorizeRead('read',$title)){$incomplete=true;continue;}
            $revision=$s->getRevisionLookup()->getRevisionByTitle($title,0,IDBAccessObject::READ_LATEST);
            if(!$revision||!$revision->userCan(RevisionRecord::DELETED_TEXT,$authority)){$incomplete=true;continue;}
            $content=$revision->getContent('main',RevisionRecord::FOR_THIS_USER,$authority);
            $reason=null;$flags=0;$invalid=0;
            if(!$content||$content->getModel()!=='SWSSchema'||!method_exists($content,'getText'))$reason='unexpected-content-model';
            elseif(strlen($content->getText())>self::MAX_SCHEMA_BYTES)$reason='schema-too-large';
            else{
                try{$data=json_decode($content->getText(),false,512,JSON_THROW_ON_ERROR);
                    if(!$data instanceof \stdClass||!($data->propertyDefinitions??null) instanceof \stdClass)$reason='unexpected-schema-shape';
                    else foreach($data->propertyDefinitions as $definition){
                        $notes=$definition instanceof \stdClass?($definition->fieldNotes??null):null;
                        if($notes instanceof \stdClass&&property_exists($notes,'annotate')){$flags++;if(!is_bool($notes->annotate))$invalid++;}
                    }
                }catch(\JsonException){$reason='invalid-json';}
            }
            $entry=['title'=>$title->getPrefixedText(),'revisionId'=>$revision->getId()];
            if($reason!==null){$incomplete=true;$uninspected[]=$entry+['reason'=>$reason];continue;}
            $inspected++;if($flags)$matches[]=$entry+['obsoleteFlags'=>$flags,'invalidFlags'=>$invalid];
        }
        return ['readOnly'=>true,'scope'=>'sws-wbb-migration-observations','version'=>1,'checkedAt'=>wfTimestamp(TS_ISO_8601),
            'extensions'=>$versions,'bridge'=>['tables'=>$tables,'conflictingTablePairs'=>$conflicts,'legacyMetadataPresent'=>$legacyMetadata,
                'legacyCacheSelectorConfigured'=>$cacheSelectorConfigured,'legacySourceSupported'=>is_string($oldSource)&&rtrim($oldSource,'/')==='https://www.wikidata.org/wiki',
                'cacheContentsInspected'=>false],
            'jobs'=>['types'=>$jobs,'scope'=>'registered-job-types-only','mayBeCached'=>true,'quiescenceVerified'=>false],
            'schemaScan'=>['basis'=>'current stored nonredirect schema revisions','inspected'=>$inspected,'matches'=>$matches,'uninspected'=>$uninspected,
                'batchComplete'=>!$incomplete,'endReached'=>!$hasMore,'nextAfterPageId'=>$hasMore?$after:null],
            'serverChecks'=>['backupVerified'=>false,'composerVerified'=>false,'configurationFileInspected'=>false,'phpWorkersVerified'=>false,'migrationExecuted'=>false]];
    }
}
