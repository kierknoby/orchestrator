<?php
declare(strict_types=1);

require_once __DIR__.'/../Engine/ConfigurationCapture.php';
require_once __DIR__.'/../Engine/CommandCompiler.php';
require_once __DIR__.'/../Engine/RecordingMediaCaptureWorkflow.php';
require_once __DIR__.'/../Engine/RecordingMediaArchive.php';

use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\CommandCompiler;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchive;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow;

function mediaFixtureCapture(string $profile,string $source,array $sections,string $capturedAt): string
{
    foreach ($sections as $name=>$rows) {
        usort($rows,static function($left,$right):int {
            return strcmp(ConfigurationCapture::encode($left),ConfigurationCapture::encode($right));
        });
        $sections[$name]=$rows;
        $hashes[$name]=hash('sha256',ConfigurationCapture::encode($rows));
    }
    $capture=['schema'=>2,'platform'=>'freepbx-config','profile'=>$profile,'source'=>$source,
        'captured_at'=>$capturedAt,'database_family'=>'MariaDB','sections'=>$sections,'hashes'=>$hashes];
    return ConfigurationCapture::encode((new ConfigurationCapture(new CommandCompiler()))->parse(ConfigurationCapture::encode($capture)));
}

function mediaFixtureSilentWav(float $seconds=0.1,int $sampleRate=8000): string
{
    if ($seconds<=0 || $seconds>1 || $sampleRate<8000 || $sampleRate>48000) {
        throw new InvalidArgumentException('Synthetic WAV duration or sample rate is out of bounds.');
    }
    $channels=1; $bitsPerSample=16;
    $sampleCount=(int)round($seconds*$sampleRate);
    $payload=str_repeat("\0",$sampleCount*$channels*($bitsPerSample/8));
    $byteRate=$sampleRate*$channels*($bitsPerSample/8);
    $blockAlign=$channels*($bitsPerSample/8);
    $format=pack('vvVVvv',1,$channels,$sampleRate,$byteRate,$blockAlign,$bitsPerSample);
    return 'RIFF'.pack('V',36+strlen($payload)).'WAVE'.'fmt '.pack('V',strlen($format)).$format
        .'data'.pack('V',strlen($payload)).$payload;
}

/** Build one valid bound media archive; $outputPath must be a new exclusive path. */
function mediaFixtureBuildArchive(string $soundsRoot,string $outputPath,string $recordingName,string $sourceId,
    string $sourceIdentity='synthetic-media-source'): array
{
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,80}$/D',$recordingName)
        || !preg_match('/^[0-9]{1,10}$/D',$sourceId) || (int)$sourceId<1 || (int)$sourceId>2147483647) {
        throw new InvalidArgumentException('Synthetic recording identity is invalid.');
    }
    $reference='custom/'.strtolower(str_replace(' ','-',$recordingName));
    if (!preg_match('/^custom\/[a-z0-9_-]+$/D',$reference)) { throw new InvalidArgumentException('Synthetic audio reference is invalid.'); }
    $audioDirectory=rtrim($soundsRoot,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'en'.DIRECTORY_SEPARATOR.'custom';
    if (!is_dir($audioDirectory) && !mkdir($audioDirectory,0700,true) && !is_dir($audioDirectory)) {
        throw new RuntimeException('Unable to create synthetic sounds directory.');
    }
    $audioPath=$audioDirectory.DIRECTORY_SEPARATOR.substr($reference,strlen('custom/')).'.wav';
    $audio=mediaFixtureSilentWav();
    $audioHandle=@fopen($audioPath,'x+b');
    if ($audioHandle===false) { throw new RuntimeException('Synthetic WAV output must be new and exclusive.'); }
    try {
        @chmod($audioPath,0600);
        $offset=0;
        while ($offset<strlen($audio)) {
            $written=fwrite($audioHandle,substr($audio,$offset));
            if ($written===false || $written===0) { throw new RuntimeException('Unable to write synthetic silent WAV.'); }
            $offset+=$written;
        }
        if (!fflush($audioHandle)) { throw new RuntimeException('Unable to finalize synthetic silent WAV.'); }
    } catch (Throwable $error) {
        fclose($audioHandle); @unlink($audioPath); throw $error;
    }
    fclose($audioHandle);
    if (!chmod($audioPath,0600)) {
        throw new RuntimeException('Unable to write synthetic silent WAV.');
    }
    $capturedAt=gmdate('Y-m-d\\TH:i:s\\Z');
    $recordings=mediaFixtureCapture('recordings',$sourceIdentity,[
        'framework'=>[['17.0.1']], 'pending_reload'=>[['false']],
        'recordings'=>[[$recordingName,$reference,'Synthetic silent recording','0','en']],
    ],$capturedAt);
    $recordingIds=mediaFixtureCapture('recording_ids',$sourceIdentity,[
        'framework'=>[['17.0.1']], 'pending_reload'=>[['false']],
        'recording_ids'=>[[$sourceId,$recordingName]],
    ],$capturedAt);
    $envelope=ConfigurationCapture::encode((new RecordingMediaCaptureWorkflow())->build(
        $recordings,$soundsRoot,['en'],['wav'],$recordingIds));
    $export=(new RecordingMediaArchive())->export($envelope,$soundsRoot,[$recordingName],$outputPath,true);
    return ['path'=>$export['path'],'files'=>$export['files'],'audio_bytes'=>$export['audio_bytes'],
        'recording_name'=>$recordingName,'source_recording_id'=>$sourceId,'source_identity'=>$sourceIdentity,
        'recordings_capture'=>$recordings,'recording_ids_capture'=>$recordingIds,'envelope'=>$envelope,
        'audio_path'=>$audioPath,'audio_sha256'=>hash('sha256',$audio)];
}
