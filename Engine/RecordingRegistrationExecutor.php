<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/RecordingRegistrationPlanner.php';

/** Executes an approved create-only recording registration plan through native addRecording(). */
final class RecordingRegistrationExecutor
{
    public function execute(string $archivePath,string $soundsDirectory,string $currentTargetCapture,array $plan,
        string $approvedPlanHash,$recordingsApi): array
    {
        if (!PlanManifest::verify($plan) || !is_string($approvedPlanHash)
            || !preg_match('/^[a-f0-9]{64}$/D',$approvedPlanHash)
            || !hash_equals($plan['plan_sha256'],$approvedPlanHash)
            || ($plan['kind']??null)!=='create_only_system_recordings_registration'
            || ($plan['status']??null)!=='review_only' || ($plan['execution_enabled']??true)!==false
            || ($plan['commands']??null)!==[] || !is_array($plan['files']??null) || !is_array($plan['operations']??null)) {
            throw new \InvalidArgumentException('A sealed registration plan with matching explicit approval is required.');
        }
        if (!is_object($recordingsApi) || !is_callable([$recordingsApi,'addRecording'])) {
            throw new \InvalidArgumentException('Native addRecording API unavailable.');
        }
        $capture=(new ConfigurationCapture(new CommandCompiler()))->parse($currentTargetCapture);
        $precondition=$plan['target_precondition']??[];
        $plannedTime=is_string($precondition['captured_at']??null)?strtotime($precondition['captured_at']):false;
        $freshTime=strtotime($capture['captured_at']); $now=time();
        if ($capture['profile']!=='recordings' || ($capture['source']??null)!==($plan['target_identity']??null)
            || ($capture['source']??null)!==($precondition['source']??null)
            || ($capture['hashes']??null)!==($precondition['hashes']??null)
            || ($capture['hashes']['recordings']??null)!==($precondition['recordings_sha256']??null)
            || $plannedTime===false || $freshTime===false || $freshTime<=$plannedTime || $freshTime>$now || $now-$freshTime>900) {
            throw new \InvalidArgumentException('Fresh target recordings evidence differs from or is not newer than the approved plan.');
        }
        $root=realpath($soundsDirectory);
        if ($root===false || $root!==rtrim($soundsDirectory,DIRECTORY_SEPARATOR) || is_link($soundsDirectory)
            || ($plan['trusted_destination']['root']??null)!==$root
            || ($plan['trusted_destination']['policy']??null)!=='native addRecording; create-only; no direct database writes') {
            throw new \InvalidArgumentException('Trusted sounds directory differs from the approved plan.');
        }
        $freshPlan=(new RecordingRegistrationPlanner())->plan($archivePath,$root,$currentTargetCapture);
        if (($freshPlan['archive']??null)!==($plan['archive']??null)
            || ($freshPlan['source']??null)!==($plan['source']??null)
            || ($freshPlan['files']??null)!==($plan['files']??null)
            || ($freshPlan['operations']??null)!==($plan['operations']??null)
            || ($freshPlan['blocked_files']??null)!==($plan['blocked_files']??null)) {
            throw new \InvalidArgumentException('Archive audio, recording definitions, or target classifications changed since planning.');
        }
        $created=[]; $already=[]; $blocked=[]; $mapping=[]; $failures=[];
        foreach ($plan['files'] as $file) {
            $name=$file['displayname'];
            if ($file['classification']==='already_matching') {
                $already[]=$name; continue;
            }
            if ($file['classification']!=='eligible_for_creation') {
                $blocked[]=['displayname'=>$name,'reason'=>$file['reason']??'registration_blocked']; continue;
            }
            $source=$file['source_record'];
            if (($source['fcode']??null)!=='0') {
                $failures[]=['displayname'=>$name,'reason'=>'feature_code_requires_authorisation']; continue;
            }
            try {
                $this->verifyApprovedAudio($root,$source['fcode_lang'],$file['audio']);
                $id=$recordingsApi->addRecording($name,$source['description'],$source['filename'],0,'',$source['fcode_lang']);
                if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || (int)$id<1) {
                    throw new \RuntimeException('Native API did not return an allocated recording ID.');
                }
                $mapping[$name]=(int)$id; $created[]=$name;
            } catch (\Throwable $error) {
                $failures[]=['displayname'=>$name,'reason'=>'native_registration_failed'];
            }
        }
        $status=$failures?($created||$already?'partial_failure':'failed'):
            ($blocked?($created||$already?'partial_failure':'blocked'):'completed');
        return ['status'=>$status,
            'execution_enabled'=>false,'approved_plan_sha256'=>$approvedPlanHash,'created'=>$created,
            'already_matching'=>$already,'blocked'=>$blocked,'failures'=>$failures,'recording_ids'=>$mapping,
            'apply_config_pending'=>(bool)$created,'reload_triggered'=>false,'database_modified_via_direct_sql'=>false,
            'native_api'=>'Recordings::addRecording'];
    }

    private function verifyApprovedAudio(string $root,string $language,array $references): void
    {
        if (!$references) { throw new \RuntimeException('Approved registration has no verified audio.'); }
        foreach ($references as $reference) {
            if (!is_array($reference) || !is_string($reference['reference']??null)
                || ($reference['language']??null)!==$language || !is_array($reference['formats']??null)
                || !$reference['formats']) {
                throw new \RuntimeException('Approved audio evidence is malformed.');
            }
            foreach ($reference['formats'] as $format=>$expected) {
                $checked=(new RecordingMediaVerifier($root,[$language],[$format]))->verify($reference['reference'],$language);
                $actual=$checked['references'][0]['formats'][$format]??null;
                if (!is_array($actual) || ($actual['status']??null)!=='available'
                    || ($actual['sha256']??null)!==($expected['sha256']??null)
                    || ($actual['size_bytes']??null)!==($expected['size_bytes']??null)) {
                    throw new \RuntimeException('Approved audio changed before native registration.');
                }
            }
        }
    }
}
