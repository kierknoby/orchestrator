<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/ConfigurationCapture.php';
require_once __DIR__.'/CommandCompiler.php';
require_once __DIR__.'/RecordingMediaArchiveInspector.php';
require_once __DIR__.'/RecordingMediaVerifier.php';
require_once __DIR__.'/PlanManifest.php';

/** Creates a sealed review plan for native System Recordings registration. */
final class RecordingRegistrationPlanner
{
    public function plan(string $archivePath,string $soundsDirectory,string $targetCaptureInput): array
    {
        $inspection=(new RecordingMediaArchiveInspector())->inspect($archivePath);
        $target=(new ConfigurationCapture(new CommandCompiler()))->parse($targetCaptureInput);
        $source=$inspection['configuration_capture'];
        if ($target['profile']!=='recordings') { throw new \InvalidArgumentException('A recordings-profile target capture is required.'); }
        $root=realpath($soundsDirectory);
        if ($root===false || !is_dir($root) || is_link($soundsDirectory) || $root!==rtrim($soundsDirectory,DIRECTORY_SEPARATOR)) {
            throw new \InvalidArgumentException('A canonical trusted local sounds directory is required.');
        }
        $sourceRows=$source['sections']['recordings']; $targetRows=$target['sections']['recordings'];
        $manifestByName=[];
        foreach ($inspection['media_manifest']['recordings'] as $item) {
            $name=$item['displayname'];
            $manifestByName[$name][]=$item['verification'];
        }
        $archiveAudio=[];
        foreach ($inspection['inventory'] as $entry) {
            if (($entry['type']??null)==='audio') { $archiveAudio[$entry['displayname'].'|'.$entry['reference'].'|'.$entry['language'].'|'.$entry['format']]=$entry; }
        }
        $sourceCounts=[]; foreach ($sourceRows as $row) { $sourceCounts[$row[0]]=($sourceCounts[$row[0]]??0)+1; }
        $selectedNames=[];
        foreach ($archiveAudio as $entry) { $selectedNames[$entry['displayname']]=true; }
        $targetByName=[]; foreach ($targetRows as $row) { $targetByName[$row[0]][]=$row; }
        $files=[]; $operations=[]; $hasBlocking=false;
        foreach ($sourceRows as $row) {
            [$name,$references,$description,$featureCode,$language]=$row;
            if (!isset($selectedNames[$name])) { continue; }
            $classification='eligible_for_creation'; $reason=null; $audioEvidence=[];
            if (($sourceCounts[$name]??0)>1 || count($targetByName[$name]??[])>1 || count($manifestByName[$name]??[])!==1) {
                $classification='duplicate_identity'; $reason='duplicate_displayname';
            } elseif ($featureCode==='1') {
                $classification='blocked_feature_code'; $reason='enabled_feature_code_requires_local_authorisation';
            } elseif ($featureCode!=='0') {
                $classification='unverifiable'; $reason='feature_code_state_unknown';
            } elseif (!isset($manifestByName[$name])) {
                $classification='unverifiable'; $reason='recording_media_manifest_missing';
            } else {
                $verification=$manifestByName[$name][0];
                $referenceList=explode('&',$references);
                if ($references==='' || count($referenceList)!==count($verification['references'])) {
                    $classification='unverifiable'; $reason='recording_audio_reference_mismatch';
                } else {
                    foreach ($referenceList as $index=>$reference) {
                        $verifiedReference=$verification['references'][$index]??null;
                        if (!is_array($verifiedReference) || ($verifiedReference['reference']??null)!==$reference) {
                            $classification='unverifiable'; $reason='recording_audio_reference_mismatch'; break;
                        }
                        $formats=[];
                        foreach (($verifiedReference['formats']??[]) as $format=>$variant) {
                            if (($variant['status']??null)!=='available') { continue; }
                            $archiveKey=$name.'|'.$reference.'|'.$language.'|'.$format;
                            $archiveEntry=$archiveAudio[$archiveKey]??null;
                            if ($archiveEntry===null) { continue; }
                            if ($archiveEntry!==null && (($archiveEntry['sha256']??null)!==($variant['sha256']??null)
                                || ($archiveEntry['size_bytes']??null)!==($variant['size_bytes']??null))) {
                                $classification='unverifiable'; $reason='archive_audio_checksum_differs_from_manifest'; break 2;
                            }
                            try {
                                $checked=(new RecordingMediaVerifier($root,[$language],[$format]))->verify($reference,$language);
                                $local=$checked['references'][0]['formats'][$format]??null;
                            } catch (\Throwable $error) { $local=null; }
                            if (is_array($local) && ($local['status']??null)==='available'
                                && ($local['sha256']??null)===$variant['sha256'] && ($local['size_bytes']??null)===$variant['size_bytes']) {
                                $formats[$format]=['sha256'=>$local['sha256'],'size_bytes'=>$local['size_bytes']];
                            }
                        }
                        if (!$formats) { $classification='unverifiable'; $reason='required_audio_missing_or_checksum_mismatch'; break; }
                        $audioEvidence[]=['reference'=>$reference,'language'=>$language,'formats'=>$formats];
                    }
                }
            }
            $existing=$targetByName[$name]??[];
            if ($classification==='eligible_for_creation' && $existing) {
                $classification=$existing[0]===$row?'already_matching':'conflicting_definition';
                $reason=$classification==='already_matching'?null:'same_displayname_has_different_definition';
            }
            if (!in_array($classification,['eligible_for_creation','already_matching'],true)) { $hasBlocking=true; }
            $record=['displayname'=>$name,'filename'=>$references,'description'=>$description,'fcode'=>$featureCode,'fcode_lang'=>$language];
            $files[]=['displayname'=>$name,'source_record'=>$record,'classification'=>$classification,'reason'=>$reason,'audio'=>$audioEvidence];
            if ($classification==='eligible_for_creation') {
                $operations[]=['operation'=>'add_recording','displayname'=>$name,'description'=>$description,'files'=>$references,
                    'fcode'=>0,'fcode_pass'=>'','fcode_lang'=>$language,'replace_existing'=>false];
            }
        }
        if (!$files) { throw new \InvalidArgumentException('Archive contains no selected System Recordings audio identities.'); }
        $plan=['kind'=>'create_only_system_recordings_registration','status'=>'review_only','execution_enabled'=>false,
            'archive'=>['sha256'=>$inspection['archive_sha256'],'files'=>$inspection['files'],'audio_bytes'=>$inspection['audio_bytes']],
            'source'=>['identity'=>$source['source'],'captured_at'=>$source['captured_at'],'recordings_sha256'=>$source['hashes']['recordings']],
            'target_identity'=>$target['source'],'target_precondition'=>['source'=>$target['source'],'profile'=>'recordings',
                'captured_at'=>$target['captured_at'],'hashes'=>$target['hashes'],'recordings_sha256'=>$target['hashes']['recordings']],
            'trusted_destination'=>['root'=>$root,'policy'=>'native addRecording; create-only; no direct database writes'],
            'files'=>$files,'operations'=>$operations,
            'blocked_files'=>array_values(array_map(static function($file){return $file['displayname'];},array_filter($files,
                static function($file){return !in_array($file['classification'],['eligible_for_creation','already_matching'],true);}))),
            'commands'=>[],'reason'=>$hasBlocking?'Review required: conflicts, unsafe identities, feature-code authorisation, or unverifiable audio block registration.':'Review-only native registration plan.' ];
        $sealed=PlanManifest::seal($plan);
        if (strlen(ConfigurationCapture::encode($sealed))>2097152) { throw new \InvalidArgumentException('Registration plan exceeds its size limit.'); }
        return $sealed;
    }
}
