<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/ConfigurationCapture.php';
require_once __DIR__.'/PlanManifest.php';
require_once __DIR__.'/ExpectedState.php';

/**
 * Prepare a narrow, create-only PJSIP extension draft for the native Core importer.
 * Upstream Core 16/17 exposes bulkhandlerValidate and bulkhandlerImport.
 * The latter defaults to replacing existing items; never enable that path implicitly.
 *
 * execute() is intentionally isolated from GUI/CLI and uses only the native Core
 * bulk handlers. It remains a low-level adapter, not an enabled repair workflow.
 */
final class NativeExtensionAdapter
{
    private const REQUIRED_PREREQUISITES=['target_identity','target_freshness','target_driver','feature_conflict_check','voicemail_emergency_review','backup_rollback'];

    /**
     * Approve a sealed plan for an external review step only; this method never writes.
     * The supplied target must be a normalized ConfigurationCapture result.
     */
    public static function preflight(array $plan,array $freshTarget): array
    {
        try {
            if (strlen(ConfigurationCapture::encode($plan))>CommandCompiler::MAX_BYTES) {
                return ['status'=>'rejected_preflight','execution_enabled'=>false,'reason'=>'Plan exceeds the supported size limit.'];
            }
            return self::checkPreflight($plan,$freshTarget);
        } catch (\Throwable $error) {
            return ['status'=>'rejected_preflight','execution_enabled'=>false,'reason'=>'Plan or target evidence is malformed.'];
        }
    }

    private static function checkPreflight(array $plan,array $freshTarget): array
    {
        $reject=static function(string $reason):array {
            return ['status'=>'rejected_preflight','execution_enabled'=>false,'reason'=>$reason];
        };
        try { $freshTarget=(new ConfigurationCapture(new CommandCompiler()))->parse(ConfigurationCapture::encode($freshTarget)); }
        catch (\Throwable $error) { return $reject('Fresh target capture is invalid.'); }
        if (!PlanManifest::verify($plan) || ($plan['status']??null)!=='review_only'
            || ($plan['commands']??null)!==[] || !is_string($plan['target']??null)
            || !is_array($plan['target_precondition']??null) || !is_array($plan['candidates']??null)
            || !is_array($plan['expected_configuration_hashes']??null)
            || !is_array($plan['projection_issues']??null) || !is_array($plan['validation_issues']??null)) {
            return $reject('Plan is unsealed, blocked, malformed, or contains executable operations.');
        }
        foreach (array_merge($plan['projection_issues'],$plan['validation_issues']) as $issue) {
            if (is_array($issue) && ($issue['severity']??null)==='block') {
                return $reject('Plan contains a blocking validation or projection issue.');
            }
        }
        $precondition=$plan['target_precondition'];
        if (($freshTarget['schema']??null)!==2 || !is_string($freshTarget['source']??null)
            || !is_string($freshTarget['profile']??null) || !is_string($freshTarget['captured_at']??null)
            || !is_array($freshTarget['sections']??null) || !is_array($freshTarget['hashes']??null)
            || ($plan['target']??null)!==$freshTarget['source']
            || ($precondition['profile']??null)!==$freshTarget['profile']
            || !is_array($precondition['hashes']??null) || $precondition['hashes']!==$freshTarget['hashes']) {
            return $reject('Fresh target identity, profile, or configuration hashes differ from the sealed precondition.');
        }
        if (!isset($freshTarget['sections']['extensions'],$freshTarget['sections']['devices'],$freshTarget['sections']['pending_reload'])) {
            return $reject('Fresh target capture lacks required extension, device, or Apply Config evidence.');
        }
        $captureHashes=[];
        foreach ($freshTarget['sections'] as $section=>$rows) {
            if (!is_string($section) || !is_array($rows)) { return $reject('Fresh target capture is malformed.'); }
            $captureHashes[$section]=hash('sha256',ConfigurationCapture::encode($rows));
        }
        if ($captureHashes!==$freshTarget['hashes']) {
            return $reject('Fresh target capture does not match its own configuration hash manifest.');
        }
        $pending=$freshTarget['sections']['pending_reload'];
        if ($pending!==[['false']] && $pending!==[['0']]) {
            return $reject('Apply Config is pending or its state is unknown.');
        }
        $beforeTime=strtotime((string)($precondition['captured_at']??''));
        $freshTime=strtotime($freshTarget['captured_at']); $now=time();
        if ($beforeTime===false || $freshTime===false || $beforeTime>$now || $now-$beforeTime>900
            || $freshTime<=$beforeTime || $freshTime>$now || $now-$freshTime>900) {
            return $reject('Plan or target capture is stale, future-dated, or not newer than the plan.');
        }
        if (count($plan['candidates'])!==2) {
            return $reject('Only one supported extension/device creation pair is eligible.');
        }

        $extensionCandidate=null; $deviceCandidate=null;
        foreach ($plan['candidates'] as $candidate) {
            if (!is_array($candidate)) { return $reject('Plan candidate records are malformed.'); }
            if (($candidate['resource']??null)==='extensions') {
                if ($extensionCandidate!==null) { return $reject('Plan contains extra extension operations.'); }
                $extensionCandidate=$candidate;
            } elseif (($candidate['resource']??null)==='devices') {
                if ($deviceCandidate!==null) { return $reject('Plan contains extra device operations.'); }
                $deviceCandidate=$candidate;
            } else {
                return $reject('Plan contains unsupported operations.');
            }
        }
        if ($extensionCandidate===null || $deviceCandidate===null
            || !self::isCreateCandidate($extensionCandidate) || !self::isCreateCandidate($deviceCandidate)
            || ($extensionCandidate['identity']??null)!==[$extensionCandidate['desired'][0]??null]
            || ($deviceCandidate['identity']??null)!==[$deviceCandidate['desired'][0]??null]
            || !array_key_exists('expected_target',$extensionCandidate) || $extensionCandidate['expected_target']!==null
            || !array_key_exists('expected_target',$deviceCandidate) || $deviceCandidate['expected_target']!==null
            || ($extensionCandidate['depends_on']??null)!==[]
            || ($deviceCandidate['depends_on']??null)!==[$extensionCandidate['id']??null]) {
            return $reject('Plan does not contain the supported extension/device dependency pair.');
        }
        $extension=$extensionCandidate['desired']; $device=$deviceCandidate['desired'];
        if (!is_array($extension) || !is_array($device) || !self::isList($extension) || !self::isList($device)
            || ($extensionCandidate['provisioning_draft']??null)!==self::prepare($extension,$device,$freshTarget)) {
            return $reject('Structured extension/device records do not reproduce the supported create-only draft.');
        }
        $extensionId=hash('sha256',ConfigurationCapture::encode(['extensions',ConfigurationCapture::encode($extensionCandidate['identity']),null,$extension]));
        $deviceId=hash('sha256',ConfigurationCapture::encode(['devices',ConfigurationCapture::encode($deviceCandidate['identity']),null,$device]));
        if (($extensionCandidate['id']??null)!==$extensionId || ($deviceCandidate['id']??null)!==$deviceId) {
            return $reject('Candidate identities do not match their structured records.');
        }
        try {
            $projection=ExpectedState::project($freshTarget,$plan['candidates'],$plan['trunk_roles']??[]);
        } catch (\Throwable $error) {
            return $reject('Expected outcome cannot be reproduced from the fresh target.');
        }
        foreach ($projection['issues'] as $issue) {
            if (($issue['severity']??null)==='block') { return $reject('Expected outcome fails configuration validation.'); }
        }
        if ($projection['hashes']!==$plan['expected_configuration_hashes']) {
            return $reject('Expected outcome is modified or fails validation against the fresh target.');
        }
        return ['status'=>'approval_ready','execution_enabled'=>false,'target'=>$freshTarget['source'],
            'profile'=>$freshTarget['profile'],'extension'=>$extension[0],'operations'=>2,
            'plan_sha256'=>$plan['plan_sha256'],'target_hashes'=>$freshTarget['hashes'],
            'expected_configuration_hashes'=>$projection['hashes'],
            'message'=>'Pre-flight passed. This result is for explicit human approval only; no operation was executed.'];
    }

    private static function isCreateCandidate(array $candidate): bool
    {
        return ($candidate['operation']??null)==='create_candidate'
            && ($candidate['state']??null)==='not_executable'
            && is_string($candidate['id']??null) && preg_match('/^[a-f0-9]{64}$/D',$candidate['id'])===1;
    }

    private static function isList(array $values): bool
    {
        return $values===[] || array_keys($values)===range(0,count($values)-1);
    }

    /** Build a sealed, non-executable review plan for one supported create pair. */
    public static function isolateCreatePlan(array $plan,array $rawTarget,string $extension): array
    {
        if (!preg_match('/^[0-9]{1,20}$/D',$extension) || $extension==='0'
            || !PlanManifest::verify($plan) || ($plan['status']??null)!=='review_only'
            || ($plan['commands']??null)!==[] || !is_array($plan['candidates']??null)
            || !is_array($plan['target_precondition']??null) || !is_array($plan['validation_issues']??null)) {
            throw new \InvalidArgumentException('Cannot isolate a malformed, unsealed, or executable reconciliation plan.');
        }
        foreach ($plan['validation_issues'] as $issue) {
            if (is_array($issue) && ($issue['severity']??null)==='block') {
                throw new \InvalidArgumentException('Blocking configuration validation prevents operation isolation.');
            }
        }
        if (($plan['target']??null)!==($rawTarget['source']??null)
            || ($plan['target_precondition']['profile']??null)!==($rawTarget['profile']??null)
            || ($plan['target_precondition']['captured_at']??null)!==($rawTarget['captured_at']??null)
            || ($plan['target_precondition']['hashes']??null)!==($rawTarget['hashes']??null)) {
            throw new \InvalidArgumentException('Reconciliation target does not match the sealed plan guards.');
        }
        foreach (['extensions','devices','pending_reload'] as $required) {
            if (!isset($rawTarget['sections'][$required])) {
                throw new \InvalidArgumentException('Target capture lacks required extension-pair evidence.');
            }
        }

        $extensionMatches=[]; $deviceMatches=[];
        foreach ($plan['candidates'] as $candidate) {
            if (!is_array($candidate)) { throw new \InvalidArgumentException('Malformed candidate in reconciliation plan.'); }
            $identity=$candidate['identity']??null;
            if (!is_array($identity) || !self::isList($identity) || count($identity)!==1
                || !is_string($identity[0]) || $identity[0]!==$extension) { continue; }
            if (($candidate['resource']??null)==='extensions') { $extensionMatches[]=$candidate; }
            if (($candidate['resource']??null)==='devices') { $deviceMatches[]=$candidate; }
        }
        if (count($extensionMatches)!==1 || count($deviceMatches)!==1) {
            throw new \InvalidArgumentException('Selection is missing or ambiguous; exactly one extension and device candidate are required.');
        }
        $extensionCandidate=$extensionMatches[0]; $deviceCandidate=$deviceMatches[0];
        if (!self::isCreateCandidate($extensionCandidate) || !self::isCreateCandidate($deviceCandidate)
            || !array_key_exists('expected_target',$extensionCandidate) || $extensionCandidate['expected_target']!==null
            || !array_key_exists('expected_target',$deviceCandidate) || $deviceCandidate['expected_target']!==null
            || ($extensionCandidate['depends_on']??null)!==[]
            || ($deviceCandidate['depends_on']??null)!==[$extensionCandidate['id']??null]
            || !isset($extensionCandidate['desired'],$deviceCandidate['desired'])
            || !is_array($extensionCandidate['desired']) || !is_array($deviceCandidate['desired'])
            || !self::isList($extensionCandidate['desired']) || !self::isList($deviceCandidate['desired'])
            || ($extensionCandidate['desired'][0]??null)!==$extension
            || ($deviceCandidate['desired'][0]??null)!==$extension || ($deviceCandidate['desired'][2]??null)!==$extension
            || ($extensionCandidate['provisioning_draft']??null)!==self::prepare($extensionCandidate['desired'],$deviceCandidate['desired'],$rawTarget)) {
            throw new \InvalidArgumentException('Selection is not a supported missing fixed PJSIP extension/device creation pair.');
        }
        $extensionId=hash('sha256',ConfigurationCapture::encode(['extensions',ConfigurationCapture::encode($extensionCandidate['identity']),null,$extensionCandidate['desired']]));
        $deviceId=hash('sha256',ConfigurationCapture::encode(['devices',ConfigurationCapture::encode($deviceCandidate['identity']),null,$deviceCandidate['desired']]));
        if ($extensionCandidate['id']!==$extensionId || $deviceCandidate['id']!==$deviceId) {
            throw new \InvalidArgumentException('Candidate identifiers do not match selected structured records.');
        }

        $selectedIds=[$extensionCandidate['id']=>true,$deviceCandidate['id']=>true];
        $deferred=[];
        foreach ($plan['candidates'] as $candidate) {
            if (!isset($selectedIds[$candidate['id']??''])) {
                $deferred[]=['id'=>$candidate['id']??null,'resource'=>$candidate['resource']??null,
                    'operation'=>$candidate['operation']??null,'identity'=>$candidate['identity']??null];
            }
        }
        try {
            $projection=ExpectedState::project($rawTarget,[$extensionCandidate,$deviceCandidate],$plan['trunk_roles']??[]);
        } catch (\Throwable $error) {
            throw new \InvalidArgumentException('Selected extension/device outcome cannot be projected safely.');
        }
        foreach ($projection['issues'] as $issue) {
            if (($issue['severity']??null)==='block') {
                throw new \InvalidArgumentException('Selected extension/device outcome has blocking validation issues.');
            }
        }
        $plan['candidates']=[$extensionCandidate,$deviceCandidate];
        $plan['expected_configuration_hashes']=$projection['hashes'];
        $plan['projection_issues']=$projection['issues'];
        $plan['deferred_operations']=$deferred;
        $plan['reason']='Isolated review-only extension/device pair. Deferred operations remain unapplied; all writes are disabled.';
        $sealed=PlanManifest::seal($plan);
        if (strlen(ConfigurationCapture::encode($sealed))>CommandCompiler::MAX_BYTES) {
            throw new \InvalidArgumentException('Isolated plan exceeds the supported size limit.');
        }
        return $sealed;
    }

    public static function prepare(array $extension,array $device,array $target): ?array
    {
        if (count($extension)!==4 || count($device)!==6) { return null; }
        [$number,$name,$cid,$voicemail]=$extension;
        if (!is_string($number) || !preg_match('/^[0-9]{1,20}$/D',$number) || $number==='0'
            || !is_string($name) || $name==='' || strlen($name)>50 || preg_match('/[\x00-\x1f\x7f]/',$name)
            || !is_string($cid) || strlen($cid)>50 || preg_match('/[\x00-\x1f\x7f]/',$cid)
            || $voicemail!=='novm' || $device[0]!==$number || $device[1]!=='pjsip' || $device[2]!==$number
            || $device[3]!=='fixed' || !in_array($device[4],[null,''],true) || !in_array($device[5],[null,''],true)) {
            return null;
        }
        $targetExtensions=$target['sections']['extensions']??null;
        $targetDevices=$target['sections']['devices']??null;
        if (!is_array($targetExtensions) || !is_array($targetDevices)) { return null; }
        foreach ($targetExtensions as $existing) {
            if (!is_array($existing) || !isset($existing[0]) || !is_string($existing[0])) { return null; }
            if ($existing[0]===$number) { return null; }
        }
        foreach ($targetDevices as $existing) {
            if (!is_array($existing) || !isset($existing[0],$existing[2]) || !is_string($existing[0]) || !is_string($existing[2])) { return null; }
            if ($existing[0]===$number || $existing[2]===$number) { return null; }
        }
        return [
            'kind'=>'create_pjsip_extension',
            'extension'=>$number,
            'display_name'=>$name,
            'outbound_cid'=>$cid,
            'voicemail'=>$voicemail,
            'native_adapter'=>[
                'validation_method'=>'Core::bulkhandlerValidate',
                'proposed_method'=>'Core::bulkhandlerImport',
                'type'=>'extensions',
                'input'=>['extension'=>$number,'name'=>$name,'tech'=>'pjsip','outboundcid'=>$cid],
                'replace_existing'=>false,
                'credential_policy'=>'generate_new_secure_secret_on_target',
            ],
            'prerequisites'=>['verified_target_driver','feature_and_extension_conflict_check','verified_no_voicemail_or_emergency_override','new_credential','backup_and_rollback'],
            'execution_enabled'=>false,
        ];
    }

    /**
     * Execute one narrowly scoped create after explicit prerequisite attestations.
     * The identity reader must query live user/device identities on the target.
     * Returns only sanitised status; generated credentials are never returned.
     */
    public static function execute($core,array $extension,array $device,array $target,callable $identityReader,array $prerequisites,callable $postOperationVerifier,string $operation='create',bool $replaceExisting=false): array
    {
        if ($operation!=='create' || $replaceExisting!==false) {
            return ['status'=>'rejected_unsupported_or_conflict','reason'=>'Only create operations with replacement disabled are accepted.','verification_required'=>true];
        }
        foreach (self::REQUIRED_PREREQUISITES as $prerequisite) {
            if (($prerequisites[$prerequisite]??false)!==true) {
                return ['status'=>'rejected_unverified_prerequisite','reason'=>'Required target prerequisite is unverified.','verification_required'=>true];
            }
        }
        $draft=self::prepare($extension,$device,$target);
        if ($draft===null || $draft['native_adapter']['replace_existing']!==false) {
            return ['status'=>'rejected_unsupported_or_conflict','reason'=>'Only a supported create-only fixed PJSIP extension draft is accepted.','verification_required'=>true];
        }
        if (!is_object($core) || !is_callable([$core,'bulkhandlerValidate']) || !is_callable([$core,'bulkhandlerImport'])) {
            return ['status'=>'rejected_unverified_prerequisite','reason'=>'Required native Core methods are unavailable.','verification_required'=>true];
        }

        try { $credential=bin2hex(random_bytes(32)); }
        catch (\Throwable $error) {
            return ['status'=>'credential_generation_failed','reason'=>'A secure extension credential could not be generated.','verification_required'=>true];
        }
        try {
            $data=$draft['native_adapter']['input'];
            // Use a per-extension cryptographically secure secret; never expose it
            // through the result, diagnostics, logs, or portable capture.
            $data['secret']=$credential;
            $validated=$core->bulkhandlerValidate('extensions',$data);
        } catch (\Throwable $error) {
            unset($credential,$data);
            return ['status'=>'validation_failed','reason'=>'Core rejected or could not validate the extension data.','verification_required'=>true];
        }
        if ($validated!==true) {
            unset($credential,$data);
            return ['status'=>'validation_failed','reason'=>'Core validation did not approve the extension data.','verification_required'=>true];
        }

        // Check for races after validation, immediately before invoking import.
        try { $identities=$identityReader($draft['extension']); }
        catch (\Throwable $error) {
            unset($credential,$data);
            return ['status'=>'identity_check_failed','reason'=>'Live user/device identity could not be rechecked.','verification_required'=>true];
        }
        if (!is_array($identities) || ($identities['user_exists']??null)!==false
            || ($identities['device_exists']??null)!==false || ($identities['device_user_exists']??null)!==false) {
            unset($credential,$data);
            return ['status'=>'rejected_identity_conflict','reason'=>'Live user or device identity is occupied or could not be confirmed clear.','verification_required'=>true];
        }

        try { $imported=$core->bulkhandlerImport('extensions',$data,false); }
        catch (\Throwable $error) {
            unset($credential,$data);
            return ['status'=>'import_failed','reason'=>'Core extension import failed; verify target state before retrying.','verification_required'=>true];
        }
        unset($credential,$data);
        if ($imported!==true) {
            return ['status'=>'import_failed','reason'=>'Core did not confirm extension import; verify target state before retrying.','verification_required'=>true];
        }
        try { $verified=$postOperationVerifier($draft['extension']); }
        catch (\Throwable $error) {
            return ['status'=>'created_pending_verification','extension'=>$draft['extension'],'operation'=>'create',
                'verification_required'=>true,'verification_status'=>'failed_to_verify'];
        }
        if ($verified!==true) {
            return ['status'=>'created_pending_verification','extension'=>$draft['extension'],'operation'=>'create',
                'verification_required'=>true,'verification_status'=>'not_confirmed'];
        }
        return ['status'=>'created_verified','extension'=>$draft['extension'],
            'operation'=>'create','verification_required'=>true,'verification_status'=>'passed'];
    }
}
