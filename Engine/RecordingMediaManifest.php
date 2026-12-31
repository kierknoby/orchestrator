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
    public function create(string $captureInput,array $verifications): array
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
        return ['version'=>self::VERSION,'capture'=>[
            'source'=>$capture['source'],'profile'=>$capture['profile'],'captured_at'=>$capture['captured_at'],
            'recordings_sha256'=>$capture['hashes']['recordings']],'recordings'=>$recordings];
    }

    /** Deterministic canonical JSON envelope with a SHA-256 integrity field. */
    public function encode(string $captureInput,array $verifications): string
    {
        $manifest=$this->canonicalValue($this->create($captureInput,$verifications));
        $integrity=hash('sha256',self::canonical($manifest));
        $manifest['integrity_sha256']=$integrity;
        $manifest=$this->canonicalValue($manifest);
        $encoded=self::canonical($manifest);
        if (strlen($encoded)>self::MAX_BYTES) { throw new \InvalidArgumentException('Media manifest exceeds 1 MB.'); }
        return $encoded;
    }

    /** Validate and return ordered per-recording verifier results for comparison. */
    public function parse(string $input,string $captureInput): array
    {
        if (strlen($input)>self::MAX_BYTES) { throw new \InvalidArgumentException('Media manifest exceeds 1 MB.'); }
        $decoded=json_decode($input,false,32,JSON_THROW_ON_ERROR);
        if (!($decoded instanceof \stdClass)) { throw new \InvalidArgumentException('Media manifest must be a JSON object.'); }
        $manifest=$this->objectToArray($decoded,0);
        if (!is_array($manifest) || array_diff(array_keys($manifest),['version','capture','recordings','integrity_sha256'])
            || count($manifest)!==4 || ($manifest['version']??null)!==self::VERSION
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
        return ['version'=>self::VERSION,'capture'=>$binding,'recordings'=>$validated];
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
