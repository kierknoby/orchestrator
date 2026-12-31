<?php
declare(strict_types=1);
require __DIR__.'/../Engine/RecordingMediaManifest.php';
require_once __DIR__.'/../Engine/RecordingMediaComparison.php';
require_once __DIR__.'/../Engine/ConfigurationCapture.php';

use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaComparison;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaManifest;

function manifestCheck(bool $condition,string $message):void
{
    if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
    echo "PASS: $message\n";
}
function mediaFixtureChecksum(string $value):array
{
    return ['status'=>'available','size_bytes'=>strlen($value),'sha256'=>hash('sha256',$value)];
}
function makeMediaFixture(array $rows,string $language='en'):array
{
    $results=[];
    foreach ($rows as $row) {
        $references=[]; $bytes=0;
        foreach (explode('&',$row[1]) as $reference) {
            $variants=['wav'=>mediaFixtureChecksum('audio:'.$row[0].':'.$reference)];
            $bytes+=$variants['wav']['size_bytes'];
            $references[]=['reference'=>$reference,'status'=>'available','formats'=>$variants];
        }
        $results[]=['language'=>$language,'references'=>$references,'candidate_file_count'=>count($references),'hashed_bytes'=>$bytes];
    }
    return $results;
}
function signCaptureFixture(array $capture):array
{
    foreach ($capture['sections'] as $name=>$rows) {
        usort($rows,static function($a,$b){return strcmp(ConfigurationCapture::encode($a),ConfigurationCapture::encode($b));});
        $capture['sections'][$name]=$rows;
        $capture['hashes'][$name]=hash('sha256',ConfigurationCapture::encode($rows));
    }
    return $capture;
}

$capture=signCaptureFixture([
    'schema'=>2,'platform'=>'freepbx-config','profile'=>'recordings','source'=>'pbx-reference',
    'captured_at'=>'2026-01-15T12:00:00Z','database_family'=>'MariaDB',
    'sections'=>['framework'=>[['17.0.1']],'pending_reload'=>[['false']],
        'recordings'=>[['After Hours','custom/after-01&custom/after-02','Description','0','en'],
            ['Welcome','custom/welcome-main&custom/welcome-alt','Description','1','en']]],
    'hashes'=>[]
]);
$captureJson=ConfigurationCapture::encode($capture);
$verification=makeMediaFixture($capture['sections']['recordings']);
$manifest=new RecordingMediaManifest();
$encoded=$manifest->encode($captureJson,$verification);
$decoded=$manifest->parse($encoded,$captureJson);
manifestCheck($decoded['recordings'][0]['verification']['references'][0]['reference']==='custom/after-01'
    && $decoded['recordings'][0]['verification']['references'][1]['reference']==='custom/after-02'
    && $decoded['recordings'][1]['verification']['references'][0]['reference']==='custom/welcome-main',
    'portable manifest preserves ordered logical references');
manifestCheck($decoded['recordings'][0]['verification']['language']==='en'
    && array_keys($decoded['recordings'][0]['verification']['references'][0]['formats'])===['wav'],
    'validated manifest preserves language and format scope');
$comparison=(new RecordingMediaComparison())->compare($decoded['recordings'][0]['verification'],$decoded['recordings'][0]['verification']);
manifestCheck($comparison['references'][0]['status']==='matching','validated manifest feeds the existing media comparison engine');
manifestCheck(strpos($encoded,'absolute_path')===false && strpos($encoded,'password')===false
    && strpos($encoded,'synthetic audio')===false,
    'manifest contains no filesystem paths, credentials, or audio payload');
manifestCheck($encoded===$manifest->encode($captureJson,$verification),'manifest encoding is deterministic');

$idCapture=signCaptureFixture([
    'schema'=>2,'platform'=>'freepbx-config','profile'=>'recording_ids','source'=>'pbx-reference',
    'captured_at'=>'2026-01-15T12:00:01Z','database_family'=>'MariaDB',
    'sections'=>['framework'=>[['17.0.1']],'pending_reload'=>[['false']],
        'recording_ids'=>[['41','After Hours'],['92','Welcome']]],'hashes'=>[]]);
$idCaptureJson=ConfigurationCapture::encode($idCapture);
$withIds=$manifest->encode($captureJson,$verification,$idCaptureJson);
$withIdsDecoded=$manifest->parse($withIds,$captureJson,$idCaptureJson);
manifestCheck($withIdsDecoded['recording_ids']['items']===[
    ['id'=>'41','displayname'=>'After Hours'],['id'=>'92','displayname'=>'Welcome']],
    'manifest binds explicitly allowlisted local IDs to unique captured display names');
manifestCheck(strpos($withIds,'fcode_pass')===false && strpos($withIds,'password')===false,
    'bound recording ID manifest never exports feature-code passwords');
$duplicateIds=$idCapture; $duplicateIds['sections']['recording_ids'][1][0]='41'; $duplicateIds=signCaptureFixture($duplicateIds);
try { $manifest->encode($captureJson,$verification,ConfigurationCapture::encode($duplicateIds)); manifestCheck(false,'duplicate local IDs rejected'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'duplicate local IDs rejected'); }
$ambiguousCapture=$capture; $ambiguousCapture['sections']['recordings'][]=$ambiguousCapture['sections']['recordings'][0];
$ambiguousCapture=signCaptureFixture($ambiguousCapture);
try { $manifest->encode(ConfigurationCapture::encode($ambiguousCapture),makeMediaFixture($ambiguousCapture['sections']['recordings']),$idCaptureJson); manifestCheck(false,'ambiguous display names rejected for ID map'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'ambiguous display names rejected for ID map'); }

$tampered=json_decode($encoded,true,32,JSON_THROW_ON_ERROR);
$tampered['recordings'][0]['verification']['language']='fr';
try { $manifest->parse(ConfigurationCapture::encode($tampered),$captureJson); manifestCheck(false,'integrity tampering rejected'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'integrity tampering rejected'); }
try { $manifest->parse(str_repeat('x',RecordingMediaManifest::MAX_BYTES+1),$captureJson); manifestCheck(false,'oversized manifest rejected'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'oversized manifest rejected'); }
$wrongCapture=$capture; $wrongCapture['source']='pbx-target'; $wrongCapture=signCaptureFixture($wrongCapture);
try { $manifest->parse($encoded,ConfigurationCapture::encode($wrongCapture)); manifestCheck(false,'mismatched capture identity rejected'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'mismatched capture identity rejected'); }
$wrongHash=$capture; $wrongHash['sections']['recordings'][0][2]='changed'; $wrongHash=signCaptureFixture($wrongHash);
try { $manifest->parse($encoded,ConfigurationCapture::encode($wrongHash)); manifestCheck(false,'mismatched recordings section hash rejected'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'mismatched recordings section hash rejected'); }
$reordered=$verification; $reordered[0]['references']=array_reverse($reordered[0]['references']);
try { $manifest->encode($captureJson,$reordered); manifestCheck(false,'ambiguous or reordered media references rejected'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'ambiguous or reordered media references rejected'); }
$duplicate=$verification; $duplicate[0]['references'][]=$duplicate[0]['references'][0]; $duplicate[0]['candidate_file_count']++;
try { $manifest->encode($captureJson,$duplicate); manifestCheck(false,'duplicate logical references rejected'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'duplicate logical references rejected'); }
$badVersion=json_decode($encoded,true,32,JSON_THROW_ON_ERROR); $badVersion['version']=99;
try { $manifest->parse(ConfigurationCapture::encode($badVersion),$captureJson); manifestCheck(false,'unsupported manifest version rejected'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'unsupported manifest version rejected'); }
$nonRecordings=$capture; $nonRecordings['profile']='identity';
try { $manifest->create(ConfigurationCapture::encode($nonRecordings),$verification); manifestCheck(false,'non-recordings capture rejected'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'non-recordings capture rejected'); }
try { $manifest->parse('{"unexpected":true}',$captureJson); manifestCheck(false,'malformed manifest rejected'); }
catch (InvalidArgumentException $exception) { manifestCheck(true,'malformed manifest rejected'); }
