<?php
declare(strict_types=1);

require_once __DIR__.'/media_capture_synthetic_fixture.php';
require_once __DIR__.'/../Engine/RecordingMediaArchiveInspector.php';
require_once __DIR__.'/../Engine/RecordingMediaImportPlanner.php';
require_once __DIR__.'/../Engine/RecordingMediaImportExecutor.php';
require_once __DIR__.'/../Engine/RecordingRegistrationPlanner.php';
require_once __DIR__.'/../Engine/RecordingRegistrationExecutor.php';
require_once __DIR__.'/../Engine/RecordingMediaIdMapper.php';

use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchiveInspector;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaImportExecutor;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaIdMapper;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaImportPlanner;
use FreePBX\modules\Orchestrator\Engine\RecordingRegistrationExecutor;
use FreePBX\modules\Orchestrator\Engine\RecordingRegistrationPlanner;

function e2eCheck(bool $condition,string $message): void
{
    if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
    echo "PASS: $message\n";
}

final class SyntheticNativeRecordingsApi
{
    public $calls=[];
    public function addRecording($name,$description,$files,$fcode=0,$fcode_pass='',$fcode_lang='')
    {
        $this->calls[]=[$name,$description,$files,$fcode,$fcode_pass,$fcode_lang];
        return 9301;
    }
}

$temporary=sys_get_temp_dir().'/orchestrator-media-e2e-'.bin2hex(random_bytes(10));
if (!mkdir($temporary,0700)) { throw new RuntimeException('Unable to create end-to-end contract directory.'); }
try {
    $recordingName='E2E Silent '.bin2hex(random_bytes(5));
    $sourceId=(string)random_int(100000,999999);
    $archivePath=$temporary.'/synthetic-media.zip';
    $source=mediaFixtureBuildArchive($temporary.'/source-sounds',$archivePath,$recordingName,$sourceId,
        'synthetic-e2e-source');
    $inspection=(new RecordingMediaArchiveInspector())->inspect($archivePath);
    e2eCheck($inspection['status']==='archive_valid' && $inspection['recording_ids']['items'][0]['id']===$sourceId,
        'generated smoke archive inspects with its synthetic source ID map');

    $target='synthetic-e2e-target';
    $sounds=$temporary.'/target-sounds';
    mkdir($sounds.'/en/custom',0700,true);
    $targetCapture=mediaFixtureCapture('recordings',$target,[
        'framework'=>[['17.0.1']], 'pending_reload'=>[['false']], 'recordings'=>[],
    ],gmdate('Y-m-d\\TH:i:s\\Z',time()-5));
    $importPlan=(new RecordingMediaImportPlanner())->plan($archivePath,$sounds,$targetCapture);
    e2eCheck($importPlan['conflicting_files']===[] && $importPlan['unverifiable_files']===[]
        && count($importPlan['operations'])===1,
        'archive creates a sealed plan with exactly one eligible missing audio file');
    try {
        (new RecordingMediaImportExecutor())->execute($archivePath,$sounds,$targetCapture,$importPlan,str_repeat('0',64));
        throw new RuntimeException('FAIL: wrong media approval was accepted.');
    } catch (InvalidArgumentException $expected) {
        e2eCheck(!is_file($sounds.'/en/custom/'.substr(strtolower(str_replace(' ','-',$recordingName)),0).'.wav'),
            'incorrect media plan approval blocks writes');
    }
    $importResult=(new RecordingMediaImportExecutor())->execute($archivePath,$sounds,$targetCapture,
        $importPlan,$importPlan['plan_sha256']);
    $installed=$sounds.'/en/custom/'.substr(strtolower(str_replace(' ','-',$recordingName)),0);
    $installed.='.wav';
    e2eCheck($importResult['status']==='completed' && count($importResult['created'])===1
        && is_file($installed) && hash_file('sha256',$installed)===$source['audio_sha256']
        && $importResult['database_modified']===false && $importResult['freepbx_reloaded']===false,
        'approved import installs only missing silent WAV and verifies its checksum');

    $registrationTarget=mediaFixtureCapture('recordings',$target,[
        'framework'=>[['17.0.1']], 'pending_reload'=>[['false']], 'recordings'=>[],
    ],gmdate('Y-m-d\\TH:i:s\\Z',time()-3));
    $registrationPlan=(new RecordingRegistrationPlanner())->plan($archivePath,$sounds,$registrationTarget);
    e2eCheck(count($registrationPlan['operations'])===1
        && $registrationPlan['files'][0]['classification']==='eligible_for_creation',
        'fresh registration plan enables only the synthetic recording');
    $approvalCapture=mediaFixtureCapture('recordings',$target,[
        'framework'=>[['17.0.1']], 'pending_reload'=>[['false']], 'recordings'=>[],
    ],gmdate('Y-m-d\\TH:i:s\\Z'));
    $api=new SyntheticNativeRecordingsApi();
    try {
        (new RecordingRegistrationExecutor())->execute($archivePath,$sounds,$approvalCapture,
            $registrationPlan,str_repeat('0',64),$api);
        throw new RuntimeException('FAIL: wrong registration approval was accepted.');
    } catch (InvalidArgumentException $expected) {
        e2eCheck($api->calls===[],'incorrect registration plan approval blocks native API calls');
    }
    $registration=(new RecordingRegistrationExecutor())->execute($archivePath,$sounds,$approvalCapture,
        $registrationPlan,$registrationPlan['plan_sha256'],$api);
    e2eCheck($registration['status']==='completed' && $registration['recording_ids']===[$recordingName=>9301]
        && $api->calls===[[$recordingName,'Synthetic silent recording','custom/'.strtolower(str_replace(' ','-',$recordingName)),0,'','en']]
        && $registration['reload_triggered']===false,
        'separate registration approval calls the native API mock and returns a fresh target ID');

    $mappingTime=gmdate('Y-m-d\\TH:i:s\\Z');
    $mappedRecord=[$recordingName,'custom/'.strtolower(str_replace(' ','-',$recordingName)),
        'Synthetic silent recording','0','en'];
    $mappedTarget=mediaFixtureCapture('recordings',$target,[
        'framework'=>[['17.0.1']], 'pending_reload'=>[['false']], 'recordings'=>[$mappedRecord],
    ],$mappingTime);
    $targetIds=mediaFixtureCapture('recording_ids',$target,[
        'framework'=>[['17.0.1']], 'pending_reload'=>[['false']], 'recording_ids'=>[['9301',$recordingName]],
    ],$mappingTime);
    $mapping=(new RecordingMediaIdMapper())->map($archivePath,$sounds,$mappedTarget,$targetIds);
    e2eCheck($mapping['status']==='complete' && $mapping['mappings']===[
        ['source_id'=>$sourceId,'target_id'=>'9301','displayname'=>$recordingName],
    ] && $mapping['configuration_modified']===false,
        'fresh target recording and ID captures map source ID to native allocated target ID');
} finally {
    $remove=function(string $path) use (&$remove): void {
        if (is_link($path) || is_file($path)) { @unlink($path); return; }
        if (!is_dir($path)) { return; }
        foreach (scandir($path)?:[] as $entry) {
            if ($entry!=='.' && $entry!=='..') { $remove($path.DIRECTORY_SEPARATOR.$entry); }
        }
        @rmdir($path);
    };
    $remove($temporary);
}
