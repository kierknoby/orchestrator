<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/RecordingMediaManifest.php';
require_once __DIR__.'/RecordingMediaArchiveInspector.php';
require_once __DIR__.'/RecordingMediaVerifier.php';

/** Resolves portable source recording IDs to verified local target IDs without writes. */
final class RecordingMediaIdMapper
{
    public function map(string $archivePath,string $soundsDirectory,string $targetCaptureInput,string $targetIdCaptureInput): array
    {
        $inspection=(new RecordingMediaArchiveInspector())->inspect($archivePath);
        $source=$inspection['configuration_capture']; $manifest=$inspection['media_manifest'];
        $target=(new ConfigurationCapture(new CommandCompiler()))->parse($targetCaptureInput);
        $targetIds=(new ConfigurationCapture(new CommandCompiler()))->parse($targetIdCaptureInput);
        $root=realpath($soundsDirectory);
        if ($target['profile']!=='recordings' || $targetIds['profile']!=='recording_ids'
            || $target['source']!==$targetIds['source'] || $root===false || $root!==rtrim($soundsDirectory,DIRECTORY_SEPARATOR)
            || is_link($soundsDirectory)) {
            throw new \InvalidArgumentException('Fresh target recordings and ID captures plus a trusted sounds root are required.');
        }
        $now=time(); $recordingTime=strtotime($target['captured_at']); $idTime=strtotime($targetIds['captured_at']);
        if ($recordingTime===false || $idTime===false || $recordingTime>$now || $idTime>$now
            || $now-$recordingTime>900 || $now-$idTime>900) {
            throw new \InvalidArgumentException('Target recordings or ID evidence is stale or future-dated.');
        }
        $sourceIdMap=$inspection['recording_ids']??null;
        if (!is_array($sourceIdMap)) {
            return ['status'=>'unresolved','archive_sha256'=>$inspection['archive_sha256'],'mappings'=>[],
                'unresolved'=>[['reason'=>'source_archive_has_no_recording_id_map']],'conflicts'=>[],
                'target'=>$target['source'],'target_recordings_sha256'=>$target['hashes']['recordings'],
                'configuration_modified'=>false];
        }
        $bound=$manifest;
        $targetIdMap=(new RecordingMediaManifest())->parseIdCapture($targetIdCaptureInput,$targetCaptureInput,false);
        $targetNames=[]; $targetIdsByName=[];
        foreach ($target['sections']['recordings'] as $row) { $targetNames[$row[0]][]=$row; }
        foreach ($targetIdMap['items'] as $item) { $targetIdsByName[$item['displayname']][]=$item['id']; }
        $sourceRows=[]; foreach ($source['sections']['recordings'] as $row) { $sourceRows[$row[0]][]=$row; }
        $inventory=[];
        foreach ($inspection['inventory'] as $entry) {
            if (($entry['type']??null)==='audio') { $inventory[$entry['displayname'].'|'.$entry['reference'].'|'.$entry['language'].'|'.$entry['format']]=$entry; }
        }
        $mappings=[]; $unresolved=[]; $conflicts=[];
        foreach ($sourceIdMap['items'] as $item) {
            $name=$item['displayname']; $sourceId=$item['id'];
            if (count($sourceRows[$name]??[])!==1 || count($targetNames[$name]??[])>1 || count($targetIdsByName[$name]??[])>1) {
                $conflicts[]=['source_id'=>$sourceId,'displayname'=>$name,'reason'=>'duplicate_or_ambiguous_identity']; continue;
            }
            $sourceRow=$sourceRows[$name][0]??null; $targetRow=$targetNames[$name][0]??null;
            if ($sourceRow===null) { $conflicts[]=['source_id'=>$sourceId,'displayname'=>$name,'reason'=>'source_id_map_not_in_capture']; continue; }
            if ($targetRow===null || !isset($targetIdsByName[$name][0])) {
                $unresolved[]=['source_id'=>$sourceId,'displayname'=>$name,'reason'=>'target_recording_missing']; continue;
            }
            if ($sourceRow!==$targetRow) {
                $conflicts[]=['source_id'=>$sourceId,'displayname'=>$name,'target_id'=>$targetIdsByName[$name][0],
                    'reason'=>'recording_definition_differs']; continue;
            }
            $recordManifest=null;
            foreach ($bound['recordings'] as $recording) { if ($recording['displayname']===$name) { $recordManifest=$recording['verification']; break; } }
            if (!is_array($recordManifest)) { $unresolved[]=['source_id'=>$sourceId,'displayname'=>$name,'reason'=>'source_media_manifest_missing']; continue; }
            $audioProblem=null;
            foreach ($recordManifest['references'] as $reference) {
                $available=0;
                foreach ($reference['formats'] as $format=>$variant) {
                    if (($variant['status']??null)!=='available') { continue; }
                    ++$available;
                    $entry=$inventory[$name.'|'.$reference['reference'].'|'.$recordManifest['language'].'|'.$format]??null;
                    if (!is_array($entry)) { $audioProblem=$reference['reference']; break; }
                    try { $targetAudio=(new RecordingMediaVerifier($root,[$recordManifest['language']],[$format]))
                        ->verify($reference['reference'],$recordManifest['language']); }
                    catch (\Throwable $error) { $targetAudio=null; }
                    $actual=$targetAudio['references'][0]['formats'][$format]??null;
                    if (is_array($actual) && ($actual['status']??null)==='available'
                        && ($actual['sha256']??null)===$entry['sha256'] && ($actual['size_bytes']??null)===$entry['size_bytes']) {
                        continue;
                    }
                    $audioProblem=$reference['reference']; break;
                }
                if ($audioProblem!==null || $available===0) { $audioProblem=$reference['reference']; break; }
            }
            if ($audioProblem!==null) {
                $unresolved[]=['source_id'=>$sourceId,'displayname'=>$name,'reason'=>'target_audio_missing_or_checksum_differs',
                    'reference'=>$audioProblem]; continue;
            }
            $mappings[]=['source_id'=>$sourceId,'target_id'=>$targetIdsByName[$name][0],'displayname'=>$name];
        }
        $status=$conflicts?($mappings||$unresolved?'partial_conflict':'conflict'):($unresolved?($mappings?'partial':'unresolved'):'complete');
        return ['status'=>$status,'archive_sha256'=>$inspection['archive_sha256'],'source'=>$source['source'],
            'target'=>$target['source'],'target_recordings_sha256'=>$target['hashes']['recordings'],
            'mappings'=>$mappings,'unresolved'=>$unresolved,'conflicts'=>$conflicts,'configuration_modified'=>false];
    }

}
