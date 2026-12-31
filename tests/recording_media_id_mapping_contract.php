<?php
declare(strict_types=1);
require_once __DIR__.'/../Engine/RecordingMediaCaptureWorkflow.php';
require_once __DIR__.'/../Engine/RecordingMediaArchive.php';
require_once __DIR__.'/../Engine/RecordingMediaIdMapper.php';

use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchive;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaIdMapper;

function idMapCheck(bool $ok,string $message):void
{
    if (!$ok) { throw new RuntimeException('FAIL: '.$message); }
    echo "PASS: $message\n";
}
function signedProfile(string $profile,string $source,array $sections):string
{
    foreach ($sections as $name=>$rows) {
        usort($rows,static function($a,$b){return strcmp(ConfigurationCapture::encode($a),ConfigurationCapture::encode($b));});
        $sections[$name]=$rows;
        $hashes[$name]=hash('sha256',ConfigurationCapture::encode($rows));
    }
    return ConfigurationCapture::encode(['schema'=>2,'platform'=>'freepbx-config','profile'=>$profile,
        'source'=>$source,'captured_at'=>gmdate('Y-m-d\\TH:i:s\\Z'),'database_family'=>'MariaDB',
        'sections'=>$sections,'hashes'=>$hashes]);
}
$temporary=sys_get_temp_dir().'/orchestrator-id-map-'.bin2hex(random_bytes(8));
mkdir($temporary,0700); mkdir($temporary.'/sounds/en/custom',0700,true);
try {
    $records=[['Prompt A','custom/prompt-a','Description A','0','en']];
    $source=signedProfile('recordings','source-pbx',['framework'=>[['17.0.1']],'pending_reload'=>[['false']], 'recordings'=>$records]);
    $idSource=signedProfile('recording_ids','source-pbx',['framework'=>[['17.0.1']],'pending_reload'=>[['false']], 'recording_ids'=>[['12','Prompt A']]]);
    file_put_contents($temporary.'/sounds/en/custom/prompt-a.wav','portable source audio');
    $envelope=(new RecordingMediaCaptureWorkflow())->build($source,$temporary.'/sounds',['en'],['wav'],$idSource);
    $archive=$temporary.'/with-ids.zip';
    (new RecordingMediaArchive())->export(ConfigurationCapture::encode($envelope),$temporary.'/sounds',['Prompt A'],$archive,true);
    $target=signedProfile('recordings','target-pbx',['framework'=>[['17.0.1']],'pending_reload'=>[['false']], 'recordings'=>$records]);
    $targetIds=signedProfile('recording_ids','target-pbx',['framework'=>[['17.0.1']],'pending_reload'=>[['false']], 'recording_ids'=>[['805','Prompt A']]]);
    $mapper=new RecordingMediaIdMapper();
    $result=$mapper->map($archive,$temporary.'/sounds',$target,$targetIds);
    idMapCheck($result['status']==='complete' && $result['mappings']===[['source_id'=>'12','target_id'=>'805','displayname'=>'Prompt A']]
        && $result['configuration_modified']===false,'source recording ID maps to fresh target ID by verified logical identity and definition');
    $targetConflict=signedProfile('recordings','target-pbx',['framework'=>[['17.0.1']],'pending_reload'=>[['false']],
        'recordings'=>[['Prompt A','custom/prompt-a','Different definition','0','en']]]);
    $conflict=$mapper->map($archive,$temporary.'/sounds',$targetConflict,$targetIds);
    idMapCheck($conflict['conflicts'][0]['reason']==='recording_definition_differs','conflicting target definitions are explicit and unresolved');
    $missingIds=signedProfile('recording_ids','target-pbx',['framework'=>[['17.0.1']],'pending_reload'=>[['false']], 'recording_ids'=>[]]);
    $missing=$mapper->map($archive,$temporary.'/sounds',$target,$missingIds);
    idMapCheck($missing['unresolved'][0]['reason']==='target_recording_missing','missing target recording ID is explicitly unresolved');
    file_put_contents($temporary.'/sounds/en/custom/prompt-a.wav','changed bytes');
    $audio=$mapper->map($archive,$temporary.'/sounds',$target,$targetIds);
    idMapCheck($audio['unresolved'][0]['reason']==='target_audio_missing_or_checksum_differs','target audio checksum mismatch prevents ID mapping');
    $duplicateIds=signedProfile('recording_ids','target-pbx',['framework'=>[['17.0.1']],'pending_reload'=>[['false']],
        'recording_ids'=>[['805','Prompt A'],['805','Prompt A']]]);
    try { $mapper->map($archive,$temporary.'/sounds',$target,$duplicateIds); throw new RuntimeException('FAIL: duplicate target IDs must fail closed'); }
    catch (InvalidArgumentException $expected) { idMapCheck(true,'duplicate target IDs are rejected as conflicting evidence'); }
    $mismatchedEnvironment=signedProfile('recording_ids','target-pbx',['framework'=>[['17.0.1']],'pending_reload'=>[['true']],
        'recording_ids'=>[['805','Prompt A']]]);
    try { $mapper->map($archive,$temporary.'/sounds',$target,$mismatchedEnvironment); throw new RuntimeException('FAIL: mismatched paired capture environment must fail closed'); }
    catch (InvalidArgumentException $expected) { idMapCheck(true,'recording and ID captures must share environment evidence'); }
    $legacyEnvelope=(new RecordingMediaCaptureWorkflow())->build($source,$temporary.'/sounds',['en'],['wav']);
    $legacy=$temporary.'/legacy.zip';
    (new RecordingMediaArchive())->export(ConfigurationCapture::encode($legacyEnvelope),$temporary.'/sounds',['Prompt A'],$legacy,true);
    $noMap=$mapper->map($legacy,$temporary.'/sounds',$target,$targetIds);
    idMapCheck($noMap['status']==='unresolved' && $noMap['unresolved'][0]['reason']==='source_archive_has_no_recording_id_map',
        'legacy archive without ID mapping remains readable and reports mapping unavailable');
} finally {
    $remove=function(string $path)use(&$remove):void {
        if (is_link($path) || is_file($path)) { unlink($path); return; }
        if (!is_dir($path)) { return; }
        foreach (scandir($path)?:[] as $entry) { if ($entry!=='.' && $entry!=='..') { $remove($path.DIRECTORY_SEPARATOR.$entry); } }
        rmdir($path);
    };
    $remove($temporary);
}
