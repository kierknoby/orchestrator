<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

/** Compare sanitized RecordingMediaVerifier results; this class performs no I/O. */
final class RecordingMediaComparison
{
    public const MAX_REFERENCES=100;
    public const MAX_FORMATS=5;
    private const MEDIA_STATUSES=['available','missing','unreadable','unsafe'];
    private const FORMATS=['wav','gsm','ulaw','alaw','sln','sln16','sln32','g722','g729','opus'];

    /**
     * Compare source and target verifier results. A target-only reference is reported
     * as additional media and is never represented as a deletion candidate.
     */
    public function compare(array $source,array $target): array
    {
        $sourceIndex=$this->validate($source,'source');
        $targetIndex=$this->validate($target,'target');
        if ($source['language']!==$target['language'] || $sourceIndex['formats']!==$targetIndex['formats']) {
            throw new \InvalidArgumentException('Source and target language and format contexts must match.');
        }
        $language=$source['language'];
        $sourceIndex=$sourceIndex['references'];
        $targetIndex=$targetIndex['references'];
        $ordered=[];
        foreach ($sourceIndex as $reference=>$variants) {
            $ordered[$reference]=true;
        }
        $results=[];
        foreach ($ordered as $reference=>$_) {
            $sourceVariants=$sourceIndex[$reference];
            $targetVariants=$targetIndex[$reference]??[];
            $formats=[];
            $names=array_keys($sourceVariants);
            foreach (array_keys($targetVariants) as $format) {
                if (!in_array($format,$names,true)) { $names[]=$format; }
            }
            foreach ($names as $format) {
                $left=$sourceVariants[$format]??null;
                $right=$targetVariants[$format]??null;
                $formats[$format]=$this->classify($left,$right);
            }
            $results[]=['reference'=>$reference,'status'=>$this->classifyReference($formats),'formats'=>$formats];
        }
        $sourceNames=array_fill_keys(array_keys($sourceIndex),true);
        $additional=[];
        foreach ($targetIndex as $reference=>$variants) {
            if (!isset($sourceNames[$reference])) {
                $formatResults=[];
                foreach ($variants as $format=>$entry) {
                    $formatResults[$format]=['status'=>$entry['status']==='available'?'additional':'unverifiable',
                        'target_status'=>$entry['status']];
                }
                $additional[]=['reference'=>$reference,'status'=>'additional','formats'=>$formatResults];
            }
        }
        return ['status'=>'compared','language'=>$language,'references'=>$results,'additional_target_media'=>$additional,
            'corrective_operations'=>false,'deletion_proposed'=>false];
    }

    /** Validate and normalize one result emitted by RecordingMediaVerifier. */
    public function validateVerificationResult(array $result): array
    {
        $validated=$this->validate($result,'media');
        $references=[];
        foreach ($validated['references'] as $reference=>$formats) {
            $references[]=['reference'=>$reference,'status'=>$this->summaryStatus($formats),'formats'=>$formats];
        }
        return ['language'=>$result['language'],'references'=>$references,
            'candidate_file_count'=>$result['candidate_file_count'],'hashed_bytes'=>$result['hashed_bytes']];
    }

    /** Compare manifest recording identities and their verifier result payloads. */
    public function compareManifests(array $sourceManifest,array $targetManifest): array
    {
        foreach ([$sourceManifest,$targetManifest] as $manifest) {
            if (($manifest['version']??null)!==RecordingMediaManifest::VERSION || !is_array($manifest['capture']??null)
                || !is_array($manifest['recordings']??null) || !$manifest['recordings']) {
                throw new \InvalidArgumentException('Validated media manifests are required.');
            }
        }
        $sourceNames=[]; $targetNames=[];
        foreach ($sourceManifest['recordings'] as $entry) {
            if (!is_array($entry) || !is_string($entry['displayname']??null) || $entry['displayname']==='' || isset($sourceNames[$entry['displayname']])) {
                throw new \InvalidArgumentException('Ambiguous source manifest recording identities.');
            }
            $sourceNames[$entry['displayname']]=$entry['verification']??null;
        }
        foreach ($targetManifest['recordings'] as $entry) {
            if (!is_array($entry) || !is_string($entry['displayname']??null) || $entry['displayname']==='' || isset($targetNames[$entry['displayname']])) {
                throw new \InvalidArgumentException('Ambiguous target manifest recording identities.');
            }
            $targetNames[$entry['displayname']]=$entry['verification']??null;
        }
        $recordings=[];
        foreach ($sourceNames as $displayname=>$source) {
            if (!isset($targetNames[$displayname])) {
                $variants=[];
                foreach ($source['references'] as $reference) {
                    foreach ($reference['formats'] as $format=>$variant) {
                        $variants[]=['reference'=>$reference['reference'],'format'=>$format,
                            'status'=>$variant['status']==='available'?'missing':'unverifiable',
                            'source_status'=>$variant['status'],'target_status'=>'missing'];
                    }
                }
                $recordings[]=['displayname'=>$displayname,'status'=>$this->classifyComparisonRows($variants),'variants'=>$variants];
                continue;
            }
            $result=$this->compare($source,$targetNames[$displayname]);
            $variants=[];
            foreach ($result['references'] as $reference) {
                foreach ($reference['formats'] as $format=>$variant) {
                    $variants[]=['reference'=>$reference['reference'],'format'=>$format]+$variant;
                }
            }
            $recordings[]=['displayname'=>$displayname,'status'=>$this->classifyComparisonRows($variants),'variants'=>$variants];
        }
        $additional=[];
        foreach ($targetNames as $displayname=>$verification) {
            if (isset($sourceNames[$displayname])) { continue; }
            $refs=[];
            foreach ($verification['references'] as $reference) {
                foreach ($reference['formats'] as $format=>$variant) {
                    $refs[]=['reference'=>$reference['reference'],'format'=>$format,
                        'status'=>$variant['status']==='available'?'additional':'unverifiable','target_status'=>$variant['status']];
                }
            }
            $additional[]=['displayname'=>$displayname,'references'=>$refs,'deletion_proposed'=>false];
        }
        return ['status'=>'compared','recordings'=>$recordings,'additional_target_recordings'=>$additional,
            'corrective_operations'=>false,'deletion_proposed'=>false];
    }

    private function classifyComparisonRows(array $rows): string
    {
        $statuses=array_column($rows,'status');
        if (in_array('different',$statuses,true)) { return 'different'; }
        if (in_array('unverifiable',$statuses,true)) { return 'unverifiable'; }
        if (in_array('missing',$statuses,true)) { return 'missing'; }
        return 'matching';
    }

    private function validate(array $result,string $side): array
    {
        if (array_diff(array_keys($result),['language','references','candidate_file_count','hashed_bytes'])
            || !isset($result['language'],$result['references'],$result['candidate_file_count'],$result['hashed_bytes'])
            || !is_int($result['candidate_file_count']) || $result['candidate_file_count']<1 || $result['candidate_file_count']>400
            || !is_int($result['hashed_bytes']) || $result['hashed_bytes']<0 || $result['hashed_bytes']>536870912
            || !is_string($result['language'])
            || !preg_match('/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8})?$/D',$result['language'])
            || !is_array($result['references']) || !$result['references'] || count($result['references'])>self::MAX_REFERENCES) {
            throw new \InvalidArgumentException('Malformed '.$side.' media verification result.');
        }
        $index=[];
        $formatSet=null;
        $availableBytes=0;
        foreach ($result['references'] as $entry) {
            if (!is_array($entry) || array_diff(array_keys($entry),['reference','status','formats'])
                || !is_string($entry['reference']??null) || !$this->validReference($entry['reference'])
                || isset($index[$entry['reference']]) || !is_string($entry['status']??null)
                || !in_array($entry['status'],self::MEDIA_STATUSES,true) || !is_array($entry['formats']??null)
                || !$entry['formats'] || count($entry['formats'])>self::MAX_FORMATS) {
                throw new \InvalidArgumentException('Malformed or ambiguous '.$side.' media verification result.');
            }
            $formats=[];
            foreach ($entry['formats'] as $format=>$variant) {
                if (!is_string($format) || !in_array($format,self::FORMATS,true) || !is_array($variant)
                    || array_diff(array_keys($variant),['status','size_bytes','sha256','reason'])
                    || !in_array($variant['status']??null,self::MEDIA_STATUSES,true) || isset($formats[$format])) {
                    throw new \InvalidArgumentException('Malformed '.$side.' format verification result.');
                }
                if ($variant['status']==='available') {
                    if (!is_int($variant['size_bytes']??null) || $variant['size_bytes']<0
                        || !is_string($variant['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$variant['sha256'])) {
                        throw new \InvalidArgumentException('Available '.$side.' media requires size and SHA-256.');
                    }
                } elseif (array_key_exists('sha256',$variant) || (isset($variant['size_bytes']) && $variant['status']!=='unsafe')) {
                    throw new \InvalidArgumentException('Unavailable '.$side.' media cannot include checksum/file metadata.');
                }
                if ($variant['status']==='unsafe' && (!is_string($variant['reason']??null)
                    || !in_array($variant['reason'],['invalid_reference','symbolic_link','non_directory_component','non_regular_file',
                        'outside_sounds_directory','size_limit_exceeded','file_changed_during_check'],true))) {
                    throw new \InvalidArgumentException('Unsafe '.$side.' media requires a known reason.');
                }
                if (isset($variant['size_bytes']) && (!is_int($variant['size_bytes']) || $variant['size_bytes']<0
                    || $variant['size_bytes']>PHP_INT_MAX)) {
                    throw new \InvalidArgumentException('Invalid '.$side.' media size.');
                }
                if ($variant['status']==='available') { $availableBytes+=$variant['size_bytes']; }
                $normalizedVariant=['status'=>$variant['status']];
                if (isset($variant['size_bytes'])) { $normalizedVariant['size_bytes']=$variant['size_bytes']; }
                if (isset($variant['sha256'])) { $normalizedVariant['sha256']=$variant['sha256']; }
                if (isset($variant['reason'])) { $normalizedVariant['reason']=$variant['reason']; }
                $formats[$format]=$normalizedVariant;
            }
            $currentFormatSet=array_keys($formats);
            sort($currentFormatSet,SORT_STRING);
            if ($formatSet!==null && $formatSet!==$currentFormatSet) {
                throw new \InvalidArgumentException('Inconsistent '.$side.' format verification scope.');
            }
            $formatSet=$currentFormatSet;
            if ($entry['status']!==$this->summaryStatus($formats)) {
                throw new \InvalidArgumentException('Ambiguous '.$side.' reference summary status.');
            }
            $index[$entry['reference']]=$formats;
        }
        if ($formatSet===null || count($index)*count($formatSet)!==$result['candidate_file_count']
            || $availableBytes!==$result['hashed_bytes']) {
            throw new \InvalidArgumentException('Inconsistent '.$side.' media verification totals.');
        }
        return ['references'=>$index,'formats'=>$formatSet];
    }

    private function classify(?array $source,?array $target): array
    {
        if ($source===null) {
            return ['status'=>$target['status']==='available'?'missing':'unverifiable','target_status'=>$target['status']];
        }
        if ($source['status']!=='available') {
            return ['status'=>'unverifiable','source_status'=>$source['status'],'target_status'=>$target['status']??'missing'];
        }
        if ($target===null || $target['status']==='missing') {
            return ['status'=>'missing','source_sha256'=>$source['sha256'],'target_status'=>$target['status']??'missing'];
        }
        if ($target['status']!=='available') {
            return ['status'=>'unverifiable','source_sha256'=>$source['sha256'],'target_status'=>$target['status']];
        }
        $same=hash_equals($source['sha256'],$target['sha256']);
        return ['status'=>$same?'matching':'different','source_sha256'=>$source['sha256'],
            'target_sha256'=>$target['sha256'],'source_size_bytes'=>$source['size_bytes'],'target_size_bytes'=>$target['size_bytes']];
    }

    private function classifyReference(array $formats): string
    {
        $statuses=array_column($formats,'status');
        if (in_array('different',$statuses,true)) { return 'different'; }
        if (in_array('unverifiable',$statuses,true)) { return 'unverifiable'; }
        if (in_array('missing',$statuses,true)) { return 'missing'; }
        return 'matching';
    }

    private function summaryStatus(array $formats): string
    {
        foreach ($formats as $variant) {
            if ($variant['status']==='unsafe') { return 'unsafe'; }
        }
        foreach ($formats as $variant) {
            if ($variant['status']==='unreadable') { return 'unreadable'; }
        }
        foreach ($formats as $variant) {
            if ($variant['status']==='available') { return 'available'; }
        }
        return 'missing';
    }

    private function validReference(string $reference): bool
    {
        if ($reference==='' || strlen($reference)>512 || strpos($reference,"\0")!==false || strpos($reference,'\\')!==false
            || $reference[0]==='/' || strpos($reference,':')!==false || strpos($reference,'.')!==false) { return false; }
        foreach (explode('/',$reference) as $segment) {
            if ($segment==='' || $segment==='.' || $segment==='..' || !preg_match('/^[A-Za-z0-9_-]+$/D',$segment)) { return false; }
        }
        return true;
    }
}
