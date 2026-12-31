<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/ConfigurationCapture.php';
require_once __DIR__.'/CommandCompiler.php';
require_once __DIR__.'/RecordingMediaVerifier.php';
require_once __DIR__.'/RecordingMediaManifest.php';
require_once __DIR__.'/ConfigurationValidator.php';

/** Local, read-only capture plus media verification and manifest envelope. */
final class RecordingMediaCaptureWorkflow
{
    public const MAX_LANGUAGES=20;
    public const MAX_FORMATS=5;
    public const MAX_TOTAL_FILE_CHECKS=4000;
    public const MAX_TOTAL_HASHED_BYTES=536870912;

    public function build(string $captureInput,string $soundsDirectory,array $languages,array $formats,?string $idCaptureInput=null): array
    {
        $capture=(new ConfigurationCapture(new CommandCompiler()))->parse($captureInput);
        if ($capture['profile']!=='recordings') { throw new \InvalidArgumentException('Local capture did not produce the recordings profile.'); }
        if (!$capture['sections']['recordings']) { throw new \InvalidArgumentException('Local recordings capture contains no verifiable recordings.'); }
        foreach ((new ConfigurationValidator())->validate($capture) as $issue) {
            if (($issue['severity']??null)==='block') { throw new \InvalidArgumentException('Recordings capture failed identity or reference validation.'); }
        }
        $languages=$this->validateSelections($languages,self::MAX_LANGUAGES,'language');
        $formats=$this->validateSelections($formats,self::MAX_FORMATS,'format');
        $totalChecks=0;
        foreach ($capture['sections']['recordings'] as $row) {
            $checks=count(explode('&',$row[1]))*count($formats);
            if ($checks<1 || $checks>RecordingMediaVerifier::MAX_FILE_CHECKS
                || $totalChecks+$checks>self::MAX_TOTAL_FILE_CHECKS) {
                throw new \InvalidArgumentException('Local media capture exceeds its aggregate verification limit.');
            }
            $totalChecks+=$checks;
        }
        $verifications=[];
        $remainingBytes=self::MAX_TOTAL_HASHED_BYTES;
        foreach ($capture['sections']['recordings'] as $row) {
            if (!in_array($row[4],$languages,true)) { throw new \InvalidArgumentException('A recording language is outside the selected language allowlist.'); }
            if ($remainingBytes<1) { throw new \InvalidArgumentException('Local media capture exceeds its aggregate byte verification limit.'); }
            $verifier=new RecordingMediaVerifier($soundsDirectory,$languages,$formats,RecordingMediaVerifier::MAX_FILE_BYTES,$remainingBytes);
            $verifications[]=$verifier->verify($row[1],$row[4]);
            $remainingBytes-=$verifications[count($verifications)-1]['hashed_bytes'];
        }
        $manifest=(new RecordingMediaManifest())->encode($captureInput,$verifications,$idCaptureInput);
        $envelope=['schema'=>1,'configuration_capture'=>$capture,'media_manifest'=>json_decode($manifest,true,32,JSON_THROW_ON_ERROR)];
        if ($idCaptureInput!==null) { $envelope['recording_id_capture']=json_decode($idCaptureInput,true,16,JSON_THROW_ON_ERROR); }
        if (strlen(ConfigurationCapture::encode($envelope))>CommandCompiler::MAX_BYTES) {
            throw new \InvalidArgumentException('Capture-media envelope exceeds 2 MB.');
        }
        return $envelope;
    }

    private function validateSelections(array $values,int $maximum,string $kind): array
    {
        if (!$values || count($values)>$maximum) { throw new \InvalidArgumentException('Invalid bounded '.$kind.' selection.'); }
        $seen=[];
        foreach ($values as $value) {
            if (!is_string($value) || isset($seen[$value])) { throw new \InvalidArgumentException('Invalid bounded '.$kind.' selection.'); }
            $seen[$value]=true;
        }
        return array_values($values);
    }
}
