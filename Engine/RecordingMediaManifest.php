<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/ConfigurationCapture.php';
require_once __DIR__.'/CommandCompiler.php';
require_once __DIR__.'/RecordingMediaComparison.php';

/** Portable, integrity-checked envelope for isolated recording media verification results. */
final class RecordingMediaManifest
{
    public const VERSION=1;
    public const MAX_BYTES=1048576;

    /** Build a manifest with one verifier result per recordings row. */
    public function create(string $captureInput,array $verifications,?string $idCaptureInput=null): array
    {
        $capture=$this->recordingsCapture($captureInput);
        if (!$this->isList($verifications) || count($verifications)!==count($capture['sections']['recordings'])) {
            throw new \InvalidArgumentException('One media verification result per recording is required.');
        }
        $comparison=new RecordingMediaComparison();
        $recordings=[];
        foreach ($capture['sections']['recordings'] as $index=>$row) {
            $verification=$comparison->validateVerificationResult($verifications[$index]);
            $references=explode('&',$row[1]);
            if ($row[0]==='' || $row[1]==='' || count($references)!==count($verification['references']) || $row[4]!==$verification['language']) {
                throw new \InvalidArgumentException('Media references or language do not match the recordings capture.');
            }
            foreach ($references as $referenceIndex=>$reference) {
                if ($verification['references'][$referenceIndex]['reference']!==$reference) {
                    throw new \InvalidArgumentException('Media reference identity or order does not match the recordings capture.');
                }
            }
            $recordings[]=['displayname'=>$row[0],'verification'=>$verification];
        }
        $manifest=['version'=>self::VERSION,'capture'=>[
            'source'=>$capture['source'],'profile'=>$capture['profile'],'captured_at'=>$capture['captured_at'],
            'recordings_sha256'=>$capture['hashes']['recordings']],'recordings'=>$recordings];
        if ($idCaptureInput!==null) { $manifest['recording_ids']=$this->validatedIdMap($idCaptureInput,$capture); }
        return $manifest;
    }

    /** Deterministic canonical JSON envelope with a SHA-256 integrity field. */
    public function encode(string $captureInput,array $verifications,?string $idCaptureInput=null): string
    {
        $manifest=$this->canonicalValue($this->create($captureInput,$verifications,$idCaptureInput));
        $integrity=hash('sha256',self::canonical($manifest));
        $manifest['integrity_sha256']=$integrity;
        $manifest=$this->canonicalValue($manifest);
        $encoded=self::canonical($manifest);
        if (strlen($encoded)>self::MAX_BYTES) { throw new \InvalidArgumentException('Media manifest exceeds 1 MB.'); }
        return $encoded;
    }

    /** Validate and return ordered per-recording verifier results for comparison. */
    public function parse(string $input,string $captureInput,?string $idCaptureInput=null): array
    {
        if (strlen($input)>self::MAX_BYTES) { throw new \InvalidArgumentException('Media manifest exceeds 1 MB.'); }
        $decoded=json_decode($input,false,32,JSON_THROW_ON_ERROR);
        if (!($decoded instanceof \stdClass)) { throw new \InvalidArgumentException('Media manifest must be a JSON object.'); }
        $manifest=$this->objectToArray($decoded,0);
        if (!is_array($manifest) || array_diff(array_keys($manifest),['version','capture','recordings','recording_ids','integrity_sha256'])
            || !in_array(count($manifest),[4,5],true) || ($manifest['version']??null)!==self::VERSION
            || !is_array($manifest['capture']??null) || !is_array($manifest['recordings']??null)
            || !is_string($manifest['integrity_sha256']??null)
            || !preg_match('/^[a-f0-9]{64}$/D',$manifest['integrity_sha256'])) {
            throw new \InvalidArgumentException('Malformed or unsupported media manifest.');
        }
        if (self::canonical($this->canonicalValue($manifest))!==$input) {
            throw new \InvalidArgumentException('Media manifest is not canonically encoded.');
        }
        $integrity=$manifest['integrity_sha256'];
        unset($manifest['integrity_sha256']);
        if (!hash_equals($integrity,hash('sha256',self::canonical($this->canonicalValue($manifest))))) {
            throw new \InvalidArgumentException('Media manifest integrity check failed.');
        }
        $capture=$this->recordingsCapture($captureInput);
        $binding=$manifest['capture'];
        if (array_diff(array_keys($binding),['source','profile','captured_at','recordings_sha256']) || count($binding)!==4
            || ($binding['source']??null)!==$capture['source'] || ($binding['profile']??null)!=='recordings'
            || ($binding['captured_at']??null)!==$capture['captured_at']
            || ($binding['recordings_sha256']??null)!==$capture['hashes']['recordings']) {
            throw new \InvalidArgumentException('Media manifest does not match the supplied recordings capture.');
        }
        if (!$this->isList($manifest['recordings']) || count($manifest['recordings'])!==count($capture['sections']['recordings'])) {
            throw new \InvalidArgumentException('Media manifest recording list is incomplete or ambiguous.');
        }
        $comparison=new RecordingMediaComparison();
        $validated=[];
        foreach ($capture['sections']['recordings'] as $index=>$row) {
            $item=$manifest['recordings'][$index];
            if (!is_array($item) || array_diff(array_keys($item),['displayname','verification']) || count($item)!==2
                || ($item['displayname']??null)!==$row[0] || !is_array($item['verification']??null)) {
                throw new \InvalidArgumentException('Media manifest recording identity or order does not match the capture.');
            }
            $verification=$comparison->validateVerificationResult($item['verification']);
            $references=explode('&',$row[1]);
            if ($row[0]==='' || $row[1]==='' || $row[4]!==$verification['language']
                || count($references)!==count($verification['references'])) {
                throw new \InvalidArgumentException('Media manifest reference count or language does not match the capture.');
            }
            foreach ($references as $referenceIndex=>$reference) {
                if ($verification['references'][$referenceIndex]['reference']!==$reference) {
                    throw new \InvalidArgumentException('Media manifest references are ambiguous or out of order.');
                }
            }
            $validated[]=['displayname'=>$row[0],'verification'=>$verification];
        }
        $result=['version'=>self::VERSION,'capture'=>$binding,'recordings'=>$validated];
        if (array_key_exists('recording_ids',$manifest)) {
            $idMap=$this->validateEmbeddedIdMap($manifest['recording_ids'],$capture);
            if ($idCaptureInput!==null && $this->validatedIdMap($idCaptureInput,$capture)!==$idMap) {
                throw new \InvalidArgumentException('Recording ID map does not match the supplied allowlisted capture.');
            }
            $result['recording_ids']=$idMap;
        } elseif ($idCaptureInput!==null) {
            throw new \InvalidArgumentException('Media manifest has no bound local recording ID map.');
        }
        return $result;
    }

    private function validatedIdMap(string $input,array $capture,bool $requireComplete=true): array
    {
        $ids=(new ConfigurationCapture(new CommandCompiler()))->parse($input);
        if ($ids['profile']!=='recording_ids' || $ids['source']!==$capture['source']) {
            throw new \InvalidArgumentException('An allowlisted same-target recording ID capture is required.');
        }
        foreach (['framework','pending_reload'] as $environmentSection) {
            if (($ids['sections'][$environmentSection]??null)!==($capture['sections'][$environmentSection]??null)) {
                throw new \InvalidArgumentException('Recording ID capture environment does not match the recordings capture.');
            }
        }
        return $this->validateIdRows($ids['sections']['recording_ids'],$capture,[
            'source'=>$ids['source'],'captured_at'=>$ids['captured_at'],
            'recordings_sha256'=>hash('sha256',ConfigurationCapture::encode($capture['sections']['recordings']))],$requireComplete);
    }

    /** Validate and normalize the separately captured allowlisted ID map. */
    public function parseIdCapture(string $input,string $captureInput,bool $requireComplete=true): array
    {
        $capture=$this->recordingsCapture($captureInput);
        return $this->validatedIdMap($input,$capture,$requireComplete);
    }

    private function validateEmbeddedIdMap($map,array $capture): array
    {
        if (!is_array($map) || array_diff(array_keys($map),['source','captured_at','recordings_sha256','items'])
            || count($map)!==4 || ($map['source']??null)!==$capture['source']
            || !is_string($map['captured_at']??null) || !is_array($map['items']??null)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D',$map['captured_at'])) {
            throw new \InvalidArgumentException('Embedded recording ID map binding is malformed.');
        }
        return $this->validateIdRows($map['items'],$capture,$map);
    }

    private function validateIdRows(array $rows,array $capture,?array $binding=null,bool $requireComplete=true): array
    {
        $idCapturedAt=$binding['captured_at']??$capture['captured_at'];
        $captureTime=strtotime($capture['captured_at']); $idTime=is_string($idCapturedAt)?strtotime($idCapturedAt):false;
        if ($captureTime===false || $idTime===false || abs($captureTime-$idTime)>900) {
            throw new \InvalidArgumentException('Recording ID capture is not contemporaneous with its recordings definition capture.');
        }
        $definitions=[];
        foreach ($capture['sections']['recordings'] as $row) {
            if ($row[0]==='' || isset($definitions[$row[0]])) { throw new \InvalidArgumentException('Recording definitions contain ambiguous display names.'); }
            $definitions[$row[0]]=true;
        }
        if (!$this->isList($rows) || count($rows)>count($definitions) || ($requireComplete && count($rows)!==count($definitions))) {
            throw new \InvalidArgumentException('Recording ID map is incomplete or ambiguous.');
        }
        $seenIds=[]; $seenNames=[]; $items=[];
        foreach ($rows as $row) {
            if (!is_array($row) || count($row)!==2) { throw new \InvalidArgumentException('Recording ID map contains malformed entries.'); }
            if (count($row)===2 && isset($row['id'],$row['displayname']) && !array_diff(array_keys($row),['id','displayname'])) {
                $id=$row['id']; $name=$row['displayname'];
            } elseif (array_keys($row)===[0,1]) { $id=$row[0]; $name=$row[1]; }
            else { throw new \InvalidArgumentException('Recording ID map contains malformed entries.'); }
            if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D',$id) || !is_string($name) || $name==''
                || !isset($definitions[$name]) || isset($seenIds[$id]) || isset($seenNames[$name])) {
                throw new \InvalidArgumentException('Recording ID map contains duplicate IDs, ambiguous names, or inconsistent definitions.');
            }
            $seenIds[$id]=true; $seenNames[$name]=true;
            $items[]=['id'=>$id,'displayname'=>$name];
        }
        usort($items,static function($a,$b){return strcmp($a['displayname'],$b['displayname']);});
        $recordingsHash=hash('sha256',ConfigurationCapture::encode($capture['sections']['recordings']));
        if ($binding!==null && ($binding['recordings_sha256']??null)!==$recordingsHash) {
            throw new \InvalidArgumentException('Recording ID map is not bound to the captured definitions.');
        }
        return ['source'=>$capture['source'],'captured_at'=>$idCapturedAt,
            'recordings_sha256'=>$recordingsHash,'items'=>$items];
    }

    private function recordingsCapture(string $input): array
    {
        $capture=(new ConfigurationCapture(new CommandCompiler()))->parse($input);
        if ($capture['profile']!=='recordings' || !isset($capture['hashes']['recordings'])) {
            throw new \InvalidArgumentException('A recordings profile capture is required for a media manifest.');
        }
        return $capture;
    }

    private function canonicalValue(array $value): array
    {
        foreach ($value as $key=>$item) {
            if (is_array($item)) {
                $value[$key]=$this->isList($item)
                    ?array_map(function($child){return is_array($child)?$this->canonicalValue($child):$child;},$item)
                    :$this->canonicalValue($item);
            }
        }
        if (!$this->isList($value)) { ksort($value,SORT_STRING); }
        return $value;
    }

    private static function canonical(array $value): string
    {
        return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }

    private function objectToArray($value,int $depth)
    {
        if ($depth>16) { throw new \InvalidArgumentException('Media manifest structure exceeds limits.'); }
        if ($value instanceof \stdClass) {
            $out=[];
            foreach (get_object_vars($value) as $key=>$item) { $out[$key]=$this->objectToArray($item,$depth+1); }
            return $out;
        }
        if (is_array($value)) {
            if (count($value)>1000) { throw new \InvalidArgumentException('Media manifest structure exceeds limits.'); }
            foreach ($value as $index=>$item) { $value[$index]=$this->objectToArray($item,$depth+1); }
        }
        return $value;
    }

    private function isList(array $value): bool
    {
        return $value===[] || array_keys($value)===range(0,count($value)-1);
    }
}
