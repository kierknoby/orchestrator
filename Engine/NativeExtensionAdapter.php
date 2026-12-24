<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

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
