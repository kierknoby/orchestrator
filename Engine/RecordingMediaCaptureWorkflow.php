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

    public function build(string $captureInput,string $soundsDirectory,array $languages,array $formats): array
    {
        $capture=(new ConfigurationCapture(new CommandCompiler()))->parse($captureInput);
        if ($capture['profile']!=='recordings') { throw new \InvalidArgumentException('Local capture did not produce the recordings profile.'); }
        foreach ((new ConfigurationValidator())->validate($capture) as $issue) {
            if (($issue['severity']??null)==='block') { throw new \InvalidArgumentException('Recordings capture failed identity or reference validation.'); }
        }
        $languages=$this->validateSelections($languages,self::MAX_LANGUAGES,'language');
        $formats=$this->validateSelections($formats,self::MAX_FORMATS,'format');
        $verifier=new RecordingMediaVerifier($soundsDirectory,$languages,$formats);
        $verifications=[];
        foreach ($capture['sections']['recordings'] as $row) {
            if (!in_array($row[4],$languages,true)) { throw new \InvalidArgumentException('A recording language is outside the selected language allowlist.'); }
            $verifications[]=$verifier->verify($row[1],$row[4]);
        }
        $manifest=(new RecordingMediaManifest())->encode($captureInput,$verifications);
        return ['schema'=>1,'configuration_capture'=>$capture,'media_manifest'=>json_decode($manifest,true,32,JSON_THROW_ON_ERROR)];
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
