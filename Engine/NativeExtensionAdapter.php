<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

/**
 * Prepare a narrow, create-only PJSIP extension draft for the native Core importer.
 * Upstream Core 16/17 exposes bulkhandlerValidate and bulkhandlerImport.
 * The latter defaults to replacing existing items; never enable that path implicitly.
 *
 * This class has no execution method. Provisioning commands remain disabled until
 * isolated tests establish behaviour, rollback and feature/module side effects.
 */
final class NativeExtensionAdapter
{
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
        foreach ($target['sections']['extensions']??[] as $existing) { if ($existing[0]===$number) return null; }
        foreach ($target['sections']['devices']??[] as $existing) { if ($existing[0]===$number || $existing[2]===$number) return null; }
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
}
