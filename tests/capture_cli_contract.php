<?php
declare(strict_types=1);

namespace Symfony\Component\Console\Command {
    class Command
    {
        public $name='';
        public $description='';
        public $arguments=[];
        public $options=[];
        public $optionDescriptions=[];
        public $optionDefaults=[];
        protected function configure():void {}
        public function setName(string $name):self { $this->name=$name; return $this; }
        public function setDescription(string $description):self { $this->description=$description; return $this; }
        public function addArgument(string $name,$mode,string $description):self { $this->arguments[$name]=$description; return $this; }
        public function addOption(string $name,?string $shortcut=null,?int $mode=null,string $description='',$default=null):self
        {
            if ($mode!==null && ($mode&self::OPTION_VALUE_NONE)===self::OPTION_VALUE_NONE && func_num_args()>=5) {
                throw new \LogicException('Cannot set a default value when using InputOption::VALUE_NONE mode.');
            }
            $this->options[$name]=$default; $this->optionDescriptions[$name]=$description; $this->optionDefaults[$name]=$default; return $this;
        }
        private const OPTION_VALUE_NONE=8;
    }
}
namespace Symfony\Component\Console\Input {
    class InputArgument { const REQUIRED=1; const OPTIONAL=2; }
    class InputOption { const VALUE_REQUIRED=1; const VALUE_IS_ARRAY=4; const VALUE_NONE=8; }
    interface InputInterface { public function getArgument(string $name); public function getOption(string $name); }
}
namespace Symfony\Component\Console\Output {
    interface OutputInterface
    {
        const OUTPUT_RAW=1;
        public function write($messages,bool $newline=false,$options=0):void;
        public function writeln($messages,$options=0):void;
    }
}
namespace {
    final class ContractFreePbxConfig
    {
        private $directory;
        public function __construct(string $directory) { $this->directory=$directory; }
        public function get(string $key) { return $key==='ASTVARLIBDIR'?$this->directory:null; }
    }
    final class ContractRecordingsApi
    {
        public $calls=[];
        public function addRecording($name,$description,$files,$fcode=0,$fcode_pass='',$fcode_lang='')
        {
            $this->calls[]=[$name,$description,$files,$fcode,$fcode_pass,$fcode_lang];
            return 500+count($this->calls);
        }
    }
    final class ContractFreePbx
    {
        private $directory;
        private $recordings;
        public function __construct(string $directory) { $this->directory=$directory; $this->recordings=new ContractRecordingsApi(); }
        public function __get(string $name)
        {
            if ($name==='Config') { return new ContractFreePbxConfig($this->directory); }
            if ($name==='Recordings') { return $this->recordings; }
            throw new RuntimeException('Unknown dynamic FreePBX service.');
        }
        public function hasRecordingCalls():bool { return $this->recordings->calls!==[]; }
        public function recordingCalls():array { return $this->recordings->calls; }
    }
    final class FreePBX
    {
        private static $instance;
        public static function Create() { return self::$instance; }
        public static function setInstance($instance):void { self::$instance=$instance; }
    }
}
namespace {
    require __DIR__.'/../Engine/OrchestrationEngine.php';
    require __DIR__.'/../Console/Orchestrator.class.php';

    use FreePBX\Console\Command\Orchestrator;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;

    final class ContractInput implements InputInterface
    {
        private $arguments;
        private $options;
        public function __construct(array $arguments,array $options) { $this->arguments=$arguments; $this->options=$options; }
        public function getArgument(string $name) { return $this->arguments[$name]??null; }
        public function getOption(string $name) { return $this->options[$name]??null; }
    }
    final class ContractOutput implements OutputInterface
    {
        public $content='';
        public function write($messages,bool $newline=false,$options=0):void { $this->content.=(string)$messages.($newline?"\n":''); }
        public function writeln($messages,$options=0):void { $this->content.=(string)$messages."\n"; }
    }
    function assertContract(bool $condition,string $message):void
    {
        if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
        echo "PASS: $message\n";
    }
    function assertValueNoneDefaultRejected():void
    {
        $command=new \Symfony\Component\Console\Command\Command();
        try {
            $command->addOption('invalid-boolean',null,\Symfony\Component\Console\Input\InputOption::VALUE_NONE,
                'Synthetic invalid declaration',false);
            throw new RuntimeException('Mock Symfony accepted an explicit VALUE_NONE default.');
        } catch (\LogicException $expected) {
            assertContract(strpos($expected->getMessage(),'Cannot set a default value')!==false,
                'mock Symfony rejects explicit defaults for VALUE_NONE boolean options');
        }
        $orchestrator=new Orchestrator();
        $configure=new ReflectionMethod($orchestrator,'configure'); $configure->setAccessible(true); $configure->invoke($orchestrator);
        assertContract(array_key_exists('authorize-audio-export',$orchestrator->options)
            && $orchestrator->options['authorize-audio-export']===null,
            'Orchestrator configures its VALUE_NONE authorization flag without a default');
    }
    function invokeCommand(string $action,string $profile='all',?string $reference=null,?string $target=null,?string $extension=null,array $extraOptions=[]):array
    {
        $command=new Orchestrator();
        $configure=new ReflectionMethod($command,'configure'); $configure->setAccessible(true); $configure->invoke($command);
        $execute=new ReflectionMethod($command,'execute'); $execute->setAccessible(true);
        $output=new ContractOutput();
        $status=$execute->invoke($command,new ContractInput(['action'=>$action,'reference'=>$reference,'target'=>$target],array_merge(['profile'=>$profile,'mapping'=>null,'extension'=>$extension,'language'=>null,'format'=>null,'recording'=>[],'authorize-audio-export'=>false,'approve'=>null],$extraOptions)),$output);
        return [$status,$output->content,$command];
    }
    function signCapture(array $capture):array
    {
        foreach ($capture['sections'] as $name=>$rows) {
            usort($rows,static function($a,$b){return strcmp(\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($a),\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($b));});
            $capture['sections'][$name]=$rows;
            $capture['hashes'][$name]=hash('sha256',\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($rows));
        }
        return $capture;
    }

    $temporary=sys_get_temp_dir().'/orchestrator-capture-cli-'.bin2hex(random_bytes(8));
    if (!mkdir($temporary,0700)) { throw new RuntimeException('Unable to create isolated test directory.'); }
    $originalPath=getenv('PATH')?:'/usr/bin:/bin';
    try {
        assertValueNoneDefaultRejected();
        $reference=(string)file_get_contents(__DIR__.'/fixtures/reference.json');
        $capturePath=$temporary.'/fixture.json';
        file_put_contents($capturePath,$reference);
        $fakePhp=$temporary.'/php';
        $fakePhpSource="#!/bin/sh\nif [ \"\${1:-}\" = '-l' ]; then exit 0; fi\ncase \"\${ORCHESTRATOR_FAKE_MODE:-capture}\" in\n  capture) cat \"\$ORCHESTRATOR_FAKE_CAPTURE\" ;;\n  sequence) n=0; [ ! -f \"\$ORCHESTRATOR_FAKE_COUNTER\" ] || n=\$(cat \"\$ORCHESTRATOR_FAKE_COUNTER\"); n=\$((n+1)); printf '%s' \"\$n\" > \"\$ORCHESTRATOR_FAKE_COUNTER\"; if [ \"\$n\" -eq 1 ]; then cat \"\$ORCHESTRATOR_FAKE_FIRST\"; else cat \"\$ORCHESTRATOR_FAKE_SECOND\"; fi ;;\n  failure) echo 'synthetic private diagnostic' >&2; exit 7 ;;\n  large) head -c 2097153 /dev/zero ;;\nesac\n";
        file_put_contents($fakePhp,$fakePhpSource);
        chmod($fakePhp,0700);
        putenv('PATH='.$temporary.PATH_SEPARATOR.$originalPath);
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.$capturePath);
        putenv('ORCHESTRATOR_FAKE_MODE=capture');

        [$status,$output,$command]=invokeCommand('capture','all');
        $captured=json_decode(trim($output),true,16,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $captured['schema']===2 && $captured['profile']==='all','capture action returns validated schema-2 JSON');
        assertContract(strpos($command->arguments['action'],'capture')!==false,'CLI advertises capture action');

        [$status,$output]=invokeCommand('capture','unregistered');
        assertContract($status===1 && strpos($output,'Unknown capture profile.')!==false,'capture rejects unregistered profile cleanly');

        putenv('ORCHESTRATOR_FAKE_CAPTURE='.__DIR__.'/fixtures/ringgroups.json');
        [$status,$output]=invokeCommand('capture','ringgroups');
        $ringCapture=json_decode(trim($output),true,20,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $ringCapture['profile']==='ringgroups'
            && count($ringCapture['sections']['ringgroups'])===2,'CLI capture supports dedicated ringgroups profile');
        $compiler=new \FreePBX\modules\Orchestrator\Engine\CommandCompiler();
        $ringCommand=$compiler->describe('ringgroups')['command'];
        assertContract(strpos($ringCommand,'`ringgroups`.`grpnum`')!==false
            && strpos($ringCommand,'`ringgroups`.`rvolume`')!==false
            && strpos($ringCommand,'`ringgroups`.`password`')===false,'ringgroups CLI command contains allowlisted columns only');
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.__DIR__.'/fixtures/ivr.json');
        [$status,$output]=invokeCommand('capture','ivr');
        $ivrCapture=json_decode(trim($output),true,20,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $ivrCapture['profile']==='ivr'
            && count($ivrCapture['sections']['ivr_entries'])===3,'CLI capture supports dedicated IVR profile');
        $ivrCommand=$compiler->describe('ivr')['command'];
        assertContract(strpos($ivrCommand,'`ivr_entries`.`selection`')!==false
            && strpos($ivrCommand,'`ivr_details`.`name`')!==false
            && strpos($ivrCommand,'`ivr_entries`.`ivr_id`')!==false
            && strpos($ivrCommand,'`ivr_details`.`id`')!==false
            && strpos($ivrCommand,'`ivr_entries`.`secret`')===false,
            'IVR CLI query uses logical parent names and only approved columns');
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.__DIR__.'/fixtures/queues.json');
        [$status,$output]=invokeCommand('capture','queues');
        $queueCapture=json_decode(trim($output),true,20,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $queueCapture['profile']==='queues'
            && count($queueCapture['sections']['queues'])===2,'CLI capture supports dedicated queues profile');
        $queueCommand=$compiler->describe('queues')['command'];
        assertContract(strpos($queueCommand,'`queues_config`.`extension`')!==false
            && strpos($queueCommand,'`queues_config`.`maxwait`')!==false
            && strpos($queueCommand,'`queues_config`.`password`')===false
            && strpos($queueCommand,'queues_details')===false,
            'queue CLI query includes approved settings and excludes password/details data');
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.__DIR__.'/fixtures/announcements.json');
        [$status,$output]=invokeCommand('capture','announcements');
        $announcementCapture=json_decode(trim($output),true,20,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $announcementCapture['profile']==='announcements'
            && count($announcementCapture['sections']['announcements'])===2,
            'CLI capture supports dedicated announcements profile');
        $announcementCommand=$compiler->describe('announcements')['command'];
        assertContract(strpos($announcementCommand,'`announcement`.`description`')!==false
            && strpos($announcementCommand,'`announcement`.`repeat_msg`')!==false
            && strpos($announcementCommand,'announcement_id')===false,
            'announcements CLI query uses the exact projection without local numeric ID');
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.__DIR__.'/fixtures/timeconditions.json');
        [$status,$output]=invokeCommand('capture','timeconditions');
        $timeCapture=json_decode(trim($output),true,20,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $timeCapture['profile']==='timeconditions'
            && count($timeCapture['sections']['timeconditions'])===2,
            'CLI capture supports dedicated timeconditions profile');
        $timeCommand=$compiler->describe('timeconditions')['command'];
        assertContract(strpos($timeCommand,'`timeconditions`.`displayname`')!==false
            && strpos($timeCommand,'`timeconditions`.`timeconditions_id`')===false
            && strpos($timeCommand,'fcc_password')===false
            && strpos($timeCommand,'`timegroups_groups`.`timegroupid`')!==false
            && strpos($timeCommand,'`timegroups_details`.`description`')!==false,
            'Time Conditions CLI query uses logical names and excludes local IDs and password');
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.__DIR__.'/fixtures/recordings.json');
        [$status,$output]=invokeCommand('capture','recordings');
        $recordingCapture=json_decode(trim($output),true,20,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $recordingCapture['profile']==='recordings'
            && count($recordingCapture['sections']['recordings'])===2,
            'CLI capture supports dedicated recordings profile');
        $recordingCommand=$compiler->describe('recordings')['command'];
        assertContract(strpos($recordingCommand,'`recordings`.`displayname`')!==false
            && strpos($recordingCommand,'`recordings`.`fcode_lang`')!==false
            && strpos($recordingCommand,'__invalid')!==false
            && strpos($recordingCommand,'recordings`.`id')===false
            && strpos($recordingCommand,'fcode_pass')===false
            && strpos($recordingCommand,'fileStatus')===false,
            'recordings CLI query excludes placeholder, local ID, password and file operations');

        $soundsRoot=$temporary.'/varlib';
        foreach (['en/custom','en_US/custom'] as $directory) { if (!is_dir($soundsRoot.'/sounds/'.$directory)) { mkdir($soundsRoot.'/sounds/'.$directory,0700,true); } }
        foreach (['after-01','after-02','welcome-main','welcome-alt'] as $name) {
            file_put_contents($soundsRoot.'/sounds/en/custom/'.$name.'.wav','synthetic '.$name);
        }
        foreach (['welcome-main','welcome-alt'] as $name) {
            file_put_contents($soundsRoot.'/sounds/en_US/custom/'.$name.'.wav','synthetic en_US '.$name);
        }
        unset($GLOBALS['freepbx']);
        \FreePBX::setInstance(new \ContractFreePbx($soundsRoot));
        assertContract(!isset($GLOBALS['freepbx']) && !isset(\FreePBX::Create()->Config)
            && !isset(\FreePBX::Create()->Recordings),
            'CLI integration resolves dynamic BMO services without globals or isset-visible properties');
        $mediaRecordingCapture=json_decode((string)file_get_contents(__DIR__.'/fixtures/recordings.json'),true,20,JSON_THROW_ON_ERROR);
        $mediaRecordingCapture['captured_at']=gmdate('Y-m-d\TH:i:s\Z');
        $mediaRecordingCapture=signCapture($mediaRecordingCapture);
        $mediaRecordingPath=$temporary.'/media-recordings.json';
        file_put_contents($mediaRecordingPath,json_encode($mediaRecordingCapture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        $mediaIdCapture=['schema'=>2,'platform'=>'freepbx-config','profile'=>'recording_ids',
            'source'=>$mediaRecordingCapture['source'],'captured_at'=>$mediaRecordingCapture['captured_at'],
            'database_family'=>'MariaDB','sections'=>['framework'=>$mediaRecordingCapture['sections']['framework'],
                'pending_reload'=>$mediaRecordingCapture['sections']['pending_reload'],
                'recording_ids'=>[['12','After Hours'],['13','Welcome']]],'hashes'=>[]];
        $mediaIdCapture=signCapture($mediaIdCapture);
        $mediaIdPath=$temporary.'/media-recording-ids.json';
        file_put_contents($mediaIdPath,json_encode($mediaIdCapture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        putenv('ORCHESTRATOR_FAKE_MODE=sequence');
        putenv('ORCHESTRATOR_FAKE_FIRST='.$mediaRecordingPath);
        putenv('ORCHESTRATOR_FAKE_SECOND='.$mediaIdPath);
        putenv('ORCHESTRATOR_FAKE_COUNTER='.$temporary.'/collector-count');
        @unlink($temporary.'/collector-count');
        [$status,$output,$command]=invokeCommand('capture-media','recordings',null,null,null,
            ['language'=>'en,en_US','format'=>'wav']);
        putenv('ORCHESTRATOR_FAKE_MODE=capture');
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.__DIR__.'/fixtures/recordings.json');
        $mediaEnvelope=json_decode(trim($output),true,32,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $mediaEnvelope['schema']===1
            && $mediaEnvelope['configuration_capture']['profile']==='recordings'
            && $mediaEnvelope['media_manifest']['version']===1
            && count($mediaEnvelope['media_manifest']['recording_ids']['items'])===2,
            'capture-media returns configuration, manifest and bound local ID map together');
        assertContract(array_key_exists('language',$command->options) && array_key_exists('format',$command->options)
            && strpos($command->arguments['action'],'capture-media')!==false,
            'capture-media help advertises bounded language and format selections');
        assertContract(strpos($command->optionDescriptions['language'],'Comma-separated language allowlist')!==false
            && strpos($command->optionDescriptions['format'],'Comma-separated format allowlist')!==false,
            'capture-media help describes language and format options actionably');
        $manifestJson=json_encode($mediaEnvelope['media_manifest'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        assertContract(strpos($manifestJson,$soundsRoot)===false && strpos($manifestJson,'synthetic after-01')===false,
            'capture-media output excludes absolute roots and audio payload');

        $envelopePath=$temporary.'/capture-media.json';
        $envelopeForExport=$output;
        file_put_contents($envelopePath,trim($envelopeForExport));
        $archiveDirectory=$temporary.'/archive-output';
        mkdir($archiveDirectory,0700);
        $archivePath=$archiveDirectory.'/cli-media.zip';
        [$status,$output,$command]=invokeCommand('export-media','all',$envelopePath,$archivePath,null,
            ['recording'=>['After Hours'],'authorize-audio-export'=>false]);
        assertContract($status===1 && strpos($output,'Explicit audio export authorisation is required.')!==false
            && !file_exists($archivePath),'export-media requires explicit audio authorisation before creating an archive');
        [$status,$output,$command]=invokeCommand('export-media','all',$envelopePath,$archivePath,null,
            ['recording'=>['After Hours'],'authorize-audio-export'=>true]);
        $archiveResult=json_decode(trim($output),true,16,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $archiveResult['status']==='archive_created'
            && $archiveResult['source_audio_modified']===false && is_file($archivePath),
            'export-media CLI creates an archive only after explicit audio authorisation');
        assertContract(array_key_exists('recording',$command->options) && array_key_exists('authorize-audio-export',$command->options)
            && strpos($command->arguments['action'],'export-media')!==false,
            'export-media help advertises exact recording selection and explicit authorisation');
        $archiveIndexPath=$temporary.'/archive-index.json';
        exec('unzip -p '.escapeshellarg($archivePath).' archive-index.json > '.escapeshellarg($archiveIndexPath),$indexOutput,$indexStatus);
        $archiveIndex=json_decode((string)file_get_contents($archiveIndexPath),true,16,JSON_THROW_ON_ERROR);
        $indexed=array_column($archiveIndex['indexed_files']??[],null,'path');
        $embeddedEnvelope=(string)shell_exec('unzip -p '.escapeshellarg($archivePath).' capture-media.json');
        assertContract($indexStatus===0 && count($indexed)===3 && isset($indexed['capture-media.json'],$indexed['audio/en/custom/after-01.wav'])
            && hash_equals($indexed['capture-media.json']['sha256'],hash('sha256',$embeddedEnvelope))
            && hash_equals($indexed['audio/en/custom/after-01.wav']['sha256'],hash('sha256','synthetic after-01')),
            'export-media CLI archive includes matching envelope and selected audio checksums');
        $zipEntries=[];
        exec('unzip -Z1 '.escapeshellarg($archivePath),$zipEntries,$zipStatus);
        assertContract($zipStatus===0 && in_array('audio/en/custom/after-01.wav',$zipEntries,true)
            && in_array('audio/en/custom/after-02.wav',$zipEntries,true)
            && !in_array('audio/en_US/custom/welcome-main.wav',$zipEntries,true),
            'export-media includes only selected custom recording variants');
        [$status,$output,$command]=invokeCommand('inspect-media-archive','all',$archivePath);
        $inspection=json_decode(trim($output),true,32,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $inspection['status']==='archive_valid'
            && $inspection['configuration_capture']['profile']==='recordings'
            && $inspection['media_manifest']['version']===1 && count($inspection['inventory'])===3
            && count($inspection['recording_ids']['items'])===2,
            'inspect-media-archive CLI returns validated capture, manifest and checksummed inventory');
        assertContract(strpos($command->arguments['action'],'inspect-media-archive')!==false,
            'CLI advertises inspect-media-archive action');
        [$status,$output,$command]=invokeCommand('plan-media-import','all',$archivePath);
        $importPlan=json_decode(trim($output),true,32,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $importPlan['kind']==='create_only_recording_media_import'
            && $importPlan['status']==='review_only' && $importPlan['execution_enabled']===false
            && \FreePBX\modules\Orchestrator\Engine\PlanManifest::verify($importPlan),
            'plan-media-import CLI emits a sealed create-only review plan with execution disabled');
        assertContract(strpos($command->arguments['action'],'plan-media-import')!==false,
            'CLI advertises plan-media-import action');
        $registrationArchivePath=$archiveDirectory.'/registration-media.zip';
        [$status,$output]=invokeCommand('export-media','all',$envelopePath,$registrationArchivePath,null,
            ['recording'=>['After Hours','Welcome'],'authorize-audio-export'=>true]);
        $mappingTarget=$mediaRecordingCapture;
        $mappingTarget['source']='synthetic-mapping-target';
        $mappingTarget['captured_at']=gmdate('Y-m-d\\TH:i:s\\Z');
        $mappingTarget=signCapture($mappingTarget);
        $mappingTargetPath=$temporary.'/mapping-target.json';
        file_put_contents($mappingTargetPath,json_encode($mappingTarget,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        $mappingIds=['schema'=>2,'platform'=>'freepbx-config','profile'=>'recording_ids',
            'source'=>$mappingTarget['source'],'captured_at'=>$mappingTarget['captured_at'],
            'database_family'=>'MariaDB','sections'=>['framework'=>$mappingTarget['sections']['framework'],
                'pending_reload'=>$mappingTarget['sections']['pending_reload'],
                'recording_ids'=>[['805','After Hours'],['806','Welcome']]],'hashes'=>[]];
        $mappingIds=signCapture($mappingIds);
        $mappingIdsPath=$temporary.'/mapping-target-ids.json';
        file_put_contents($mappingIdsPath,json_encode($mappingIds,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        putenv('ORCHESTRATOR_FAKE_MODE=sequence');
        putenv('ORCHESTRATOR_FAKE_FIRST='.$mappingTargetPath);
        putenv('ORCHESTRATOR_FAKE_SECOND='.$mappingIdsPath);
        @unlink($temporary.'/collector-count');
        [$status,$output,$command]=invokeCommand('map-recording-ids','all',$registrationArchivePath);
        putenv('ORCHESTRATOR_FAKE_MODE=capture');
        $mappingResult=json_decode(trim($output),true,32,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $mappingResult['status']==='complete'
            && $mappingResult['mappings']===[
                ['source_id'=>'12','target_id'=>'805','displayname'=>'After Hours'],
                ['source_id'=>'13','target_id'=>'806','displayname'=>'Welcome']]
            && $mappingResult['configuration_modified']===false,
            'map-recording-ids CLI captures fresh target metadata and IDs and reports mappings without dependent writes');
        assertContract(strpos($command->arguments['action'],'map-recording-ids')!==false,
            'CLI advertises map-recording-ids action');
        $registrationTargetCapture=json_decode((string)file_get_contents(__DIR__.'/fixtures/recordings.json'),true,20,JSON_THROW_ON_ERROR);
        $registrationTargetCapture['captured_at']=gmdate('Y-m-d\\TH:i:s\\Z',time()-5);
        $registrationTargetCapture['sections']['recordings']=[];
        $registrationTargetCapture['hashes']['recordings']=hash('sha256',
            \FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode([]));
        $registrationTargetPath=$temporary.'/registration-target.json';
        file_put_contents($registrationTargetPath,json_encode($registrationTargetCapture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.$registrationTargetPath);
        $registrationPlanPath=$temporary.'/registration-plan.json';
        [$status,$output,$command]=invokeCommand('plan-recording-registration','all',$registrationArchivePath);
        $registrationPlan=json_decode(trim($output),true,32,JSON_THROW_ON_ERROR);
        file_put_contents($registrationPlanPath,json_encode($registrationPlan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        assertContract($status===0 && $registrationPlan['kind']==='create_only_system_recordings_registration'
            && \FreePBX\modules\Orchestrator\Engine\PlanManifest::verify($registrationPlan)
            && $registrationPlan['files'][0]['classification']==='eligible_for_creation'
            && $registrationPlan['files'][1]['classification']==='blocked_feature_code',
            'registration planner seals selected recording identities and blocks enabled feature codes');
        assertContract(strpos($command->arguments['action'],'plan-recording-registration')!==false,
            'CLI advertises native recording registration planning');
        $freshRegistrationCapture=$registrationTargetCapture;
        $freshRegistrationCapture['captured_at']=gmdate('Y-m-d\\TH:i:s\\Z');
        $freshRegistrationCapture['sections']['recordings']=[];
        $freshRegistrationCapture['hashes']['recordings']=hash('sha256',
            \FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode([]));
        $freshRegistrationCapturePath=$temporary.'/fresh-registration-capture.json';
        file_put_contents($freshRegistrationCapturePath,json_encode($freshRegistrationCapture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.$freshRegistrationCapturePath);
        [$status,$output]=invokeCommand('apply-recording-registration','all',$registrationArchivePath,$registrationPlanPath);
        assertContract($status===1 && strpos($output,'explicit --approve')!==false,
            'registration execution requires explicit plan approval');
        [$status,$output,$command]=invokeCommand('apply-recording-registration','all',$registrationArchivePath,$registrationPlanPath,null,
            ['approve'=>str_repeat('0',64)]);
        assertContract($status===1 && strpos($output,'matching explicit approval')!==false
            && \FreePBX::Create()->recordingCalls()===[],
            'registration executor rejects mismatched approval before native API invocation');
        [$status,$output,$command]=invokeCommand('apply-recording-registration','all',$registrationArchivePath,$registrationPlanPath,null,
            ['approve'=>$registrationPlan['plan_sha256']]);
        $registrationResult=json_decode(trim($output),true,24,JSON_THROW_ON_ERROR);
        assertContract($status===1 && $registrationResult['status']==='partial_failure'
            && $registrationResult['recording_ids']['After Hours']===501
            && $registrationResult['blocked'][0]['displayname']==='Welcome'
            && $registrationResult['apply_config_pending']===true && $registrationResult['reload_triggered']===false
            && \FreePBX::Create()->recordingCalls()===[['After Hours','After-hours greeting','custom/after-01&custom/after-02',0,'','en']],
            'registration uses native addRecording with reference string, fcode disabled, empty password, and returns allocated IDs without reload');
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.$freshRegistrationCapturePath);
        $applyDestination=$soundsRoot.'/sounds/en/custom/after-02.wav';
        unlink($applyDestination);
        [$status,$output]=invokeCommand('plan-media-import','all',$archivePath);
        $applyPlan=json_decode(trim($output),true,32,JSON_THROW_ON_ERROR);
        $applyPlanPath=$temporary.'/apply-plan.json';
        file_put_contents($applyPlanPath,json_encode($applyPlan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        $freshApplyCapture=$registrationTargetCapture;
        $freshApplyCapture['captured_at']=gmdate('Y-m-d\\TH:i:s\\Z');
        $freshApplyCapturePath=$temporary.'/fresh-apply-capture.json';
        file_put_contents($freshApplyCapturePath,json_encode($freshApplyCapture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.$freshApplyCapturePath);
        [$status,$output]=invokeCommand('apply-media-import','all',$archivePath,$applyPlanPath);
        assertContract($status===1 && strpos($output,'Explicit --approve=<plan-hash> is required.')!==false
            && !file_exists($applyDestination),'apply-media-import refuses execution without explicit plan approval');
        [$status,$output,$command]=invokeCommand('apply-media-import','all',$archivePath,$applyPlanPath,null,
            ['approve'=>str_repeat('0',64)]);
        assertContract($status===1 && strpos($output,'matching hash approval')!==false && !file_exists($applyDestination),
            'apply-media-import rejects a non-matching approval hash before writing');
        [$status,$output,$command]=invokeCommand('apply-media-import','all',$archivePath,$applyPlanPath,null,
            ['approve'=>$applyPlan['plan_sha256']]);
        $applyResult=json_decode(trim($output),true,24,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $applyResult['status']==='completed'
            && $applyResult['created']===['audio/en/custom/after-02.wav']
            && $applyResult['database_modified']===false && $applyResult['freepbx_reloaded']===false
            && hash_equals(hash('sha256','synthetic after-02'),hash_file('sha256',$applyDestination)),
            'apply-media-import uses fresh capture, creates only the approved missing file and returns structured verification');
        assertContract(array_key_exists('approve',$command->options)
            && strpos($command->arguments['action'],'apply-media-import')!==false,
            'apply-media-import help advertises the explicit plan-hash approval option');
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.__DIR__.'/fixtures/recordings.json');
        $malformedArchivePath=$temporary.'/malformed.zip';
        file_put_contents($malformedArchivePath,'not a zip archive');
        [$status,$output]=invokeCommand('inspect-media-archive','all',$malformedArchivePath);
        assertContract($status===1 && strpos($output,'Orchestrator:')===0,
            'inspect-media-archive rejects malformed archive input with a non-zero status');
        [$status,$output]=invokeCommand('export-media','all',$envelopePath,$archivePath,null,
            ['recording'=>['After Hours'],'authorize-audio-export'=>true]);
        assertContract($status===1 && strpos($output,'never overwritten')!==false,
            'export-media refuses to overwrite an existing archive');

        putenv('ORCHESTRATOR_FAKE_MODE=sequence');
        putenv('ORCHESTRATOR_FAKE_FIRST='.$mediaRecordingPath);
        putenv('ORCHESTRATOR_FAKE_SECOND='.$mediaIdPath);
        @unlink($temporary.'/collector-count');
        [$status,$output]=invokeCommand('capture-media','all',null,null,null,
            ['language'=>'en,en_US','format'=>'wav']);
        putenv('ORCHESTRATOR_FAKE_MODE=capture');
        assertContract($status===0 && json_decode(trim($output),true,32,JSON_THROW_ON_ERROR)['configuration_capture']['profile']==='recordings',
            'capture-media always captures the recordings profile');
        [$status,$output]=invokeCommand('capture-media','recordings',null,null,null,
            ['language'=>'en,../escape','format'=>'wav']);
        assertContract($status===1 && strpos($output,'../escape')===false,
            'capture-media rejects unsafe selection with sanitized error');

        putenv('ORCHESTRATOR_FAKE_CAPTURE='.$capturePath);

        [$status,$output]=invokeCommand('collect','all');
        assertContract($status===0 && strpos($output,'ORCHESTRATOR_PAYLOAD_V2')!==false,'collect still emits portable inspection script');

        putenv('ORCHESTRATOR_FAKE_MODE=failure');
        [$status,$output]=invokeCommand('capture','identity');
        assertContract($status===1 && strpos($output,'Local read-only collector failed')!==false
            && strpos($output,'synthetic private diagnostic')===false,'collector failure is clean and sensitive stderr is not exposed');

        putenv('ORCHESTRATOR_FAKE_MODE=large');
        [$status,$output]=invokeCommand('capture','identity');
        assertContract($status===1 && strpos($output,'output exceeds 2 MB')!==false,'collector output limit enforced');

        $engine=new \FreePBX\modules\Orchestrator\Engine\OrchestrationEngine();
        $fresh=$engine->import((string)file_get_contents(__DIR__.'/fixtures/target.json'));
        $fresh['captured_at']=gmdate('Y-m-d\\TH:i:s\\Z');
        $freshPath=$temporary.'/fresh-target.json';
        file_put_contents($freshPath,\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($fresh));
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.$freshPath);
        putenv('ORCHESTRATOR_FAKE_MODE=capture');
        $base=$fresh; $base['captured_at']=gmdate('Y-m-d\\TH:i:s\\Z',time()-30);
        $reference=$base;
        $reference['sections']['extensions'][]=['999','CLI Preflight','','novm'];
        $reference['sections']['devices'][]=['999','pjsip','999','fixed','',''];
        $reference=signCapture($reference); $base=signCapture($base);
        $plan=$engine->plan(\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($reference),\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($base));
        $planPath=$temporary.'/plan.json';
        file_put_contents($planPath,\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($plan));
        [$status,$output,$command]=invokeCommand('preflight-create','all',$planPath);
        $approval=json_decode(trim($output),true,16,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $approval['status']==='approval_ready' && $approval['execution_enabled']===false
            && $approval['extension']==='999','preflight-create returns approval-ready JSON after fresh engine capture');
        assertContract(strpos($command->arguments['action'],'preflight-create')!==false,'CLI advertises preflight-create action');

        $tampered=$plan; $tampered['target']='different-target';
        $tamperedPath=$temporary.'/tampered-plan.json';
        file_put_contents($tamperedPath,\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($tampered));
        [$status,$output]=invokeCommand('preflight-create','all',$tamperedPath);
        $rejected=json_decode(trim($output),true,16,JSON_THROW_ON_ERROR);
        assertContract($status!==0 && $rejected['status']==='rejected_preflight' && $rejected['execution_enabled']===false,
            'preflight-create rejects tampered sealed plan with structured non-zero result');

        [$status,$output]=invokeCommand('preflight-create','all','-');
        $rejected=json_decode(trim($output),true,16,JSON_THROW_ON_ERROR);
        assertContract($status!==0 && $rejected['status']==='rejected_preflight',
            'preflight-create refuses stdin or a supplied capture as the plan evidence');

        putenv('ORCHESTRATOR_FAKE_MODE=failure');
        [$status,$output]=invokeCommand('preflight-create','all',$planPath);
        $rejected=json_decode(trim($output),true,16,JSON_THROW_ON_ERROR);
        assertContract($status!==0 && $rejected['status']==='rejected_preflight'
            && strpos($output,'synthetic private diagnostic')===false,
            'preflight-create rejects unavailable fresh local capture without leaking diagnostics');

        $pairTarget=$engine->import((string)file_get_contents(__DIR__.'/fixtures/target.json'));
        $pairReference=$pairTarget;
        $pairReference['sections']['extensions'][]=['999','Selected CLI User','','novm'];
        $pairReference['sections']['devices'][]=['999','pjsip','999','fixed','',''];
        $pairReference['sections']['extensions'][]=['888','Deferred CLI User','','novm'];
        $pairReference['sections']['devices'][]=['888','pjsip','888','fixed','',''];
        $pairTarget['captured_at']=gmdate('Y-m-d\\TH:i:s\\Z',time()-30);
        $pairReference['captured_at']=$pairTarget['captured_at'];
        $pairTarget=signCapture($pairTarget); $pairReference=signCapture($pairReference);
        $pairReferencePath=$temporary.'/pair-reference.json'; $pairTargetPath=$temporary.'/pair-target.json';
        file_put_contents($pairReferencePath,\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($pairReference));
        file_put_contents($pairTargetPath,\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($pairTarget));
        [$normalStatus,$normalOutput]=invokeCommand('reconcile','all',$pairReferencePath,$pairTargetPath);
        $normalPlan=json_decode(trim($normalOutput),true,20,JSON_THROW_ON_ERROR);
        assertContract($normalStatus===2 && count($normalPlan['candidates'])===4 && !isset($normalPlan['deferred_operations']),
            'reconcile without --extension preserves normal full-plan behavior');
        [$status,$output,$command]=invokeCommand('reconcile','all',$pairReferencePath,$pairTargetPath,'999');
        $isolated=json_decode(trim($output),true,20,JSON_THROW_ON_ERROR);
        assertContract($status===2 && count($isolated['candidates'])===2 && count($isolated['deferred_operations'])===2
            && $isolated['status']==='review_only','reconcile --extension isolates one operation pair and identifies deferred operations');
        $originalPlan=$engine->plan(\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($pairReference),\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($pairTarget));
        assertContract($isolated['target_precondition']===$originalPlan['target_precondition']
            && $isolated['preflight']===$originalPlan['preflight']
            && \FreePBX\modules\Orchestrator\Engine\PlanManifest::verify($isolated),'isolated plan retains complete target guards and is resealed');
        $selectedHashes=$isolated['expected_configuration_hashes'];
        $fullHashes=$isolated['target_precondition']['hashes'];
        assertContract($selectedHashes['extensions']!==$fullHashes['extensions'] && $selectedHashes['devices']!==$fullHashes['devices']
            && $selectedHashes['trunks']===$fullHashes['trunks'],'expected hashes reflect only selected pair against target state');
        assertContract(array_key_exists('extension',$command->options),'CLI exposes optional extension selector');

        [$status,$output]=invokeCommand('reconcile','all',$pairReferencePath,$pairTargetPath,'100');
        assertContract($status===1 && strpos($output,'missing or ambiguous')!==false,
            'reconcile --extension rejects selections without a unique missing pair');

        $unsupportedReference=$pairTarget;
        $unsupportedReference['sections']['extensions'][]=['777','Unsupported CLI User','','novm'];
        $unsupportedReference['sections']['devices'][]=['777','chan_sip','777','fixed','',''];
        $unsupportedReference=signCapture($unsupportedReference);
        $unsupportedPath=$temporary.'/unsupported-reference.json';
        file_put_contents($unsupportedPath,\FreePBX\modules\Orchestrator\Engine\ConfigurationCapture::encode($unsupportedReference));
        [$status,$output]=invokeCommand('reconcile','all',$unsupportedPath,$pairTargetPath,'777');
        assertContract($status!==0,
            'reconcile --extension rejects unsupported device technology');

        $compiler=new \FreePBX\modules\Orchestrator\Engine\CommandCompiler();
        $command=$compiler->compile('identity');
        $manifest=(new \FreePBX\modules\Orchestrator\Engine\CommandCompiler())->describe('identity');
        $payloadStart=strpos($manifest['command'],"<<'ORCHESTRATOR_PAYLOAD_V2'\n")+strlen("<<'ORCHESTRATOR_PAYLOAD_V2'\n");
        $payloadEnd=strpos($manifest['command'],"\nORCHESTRATOR_PAYLOAD_V2\n",$payloadStart);
        $payload=substr($manifest['command'],$payloadStart,$payloadEnd-$payloadStart);
        $tampered=$payload."\necho 'untrusted';\n";
        assertContract(hash_equals($manifest['payload_sha256'],hash('sha256',$payload."\n"))
            && !hash_equals($manifest['payload_sha256'],hash('sha256',$tampered)),'modified payload cannot match compiled checksum');
        echo "CLI contract checks passed; fake PHP prevented collector/database execution.\n";
    } finally {
        putenv('PATH='.$originalPath);
        putenv('ORCHESTRATOR_FAKE_CAPTURE');
        putenv('ORCHESTRATOR_FAKE_MODE');
        putenv('ORCHESTRATOR_FAKE_FIRST');
        putenv('ORCHESTRATOR_FAKE_SECOND');
        putenv('ORCHESTRATOR_FAKE_COUNTER');
        $remove=function($path)use(&$remove) {
            if (is_link($path) || is_file($path)) { unlink($path); return; }
            if (!is_dir($path)) { return; }
            foreach (scandir($path) as $entry) { if ($entry!=='.' && $entry!=='..') { $remove($path.'/'.$entry); } }
            rmdir($path);
        };
        $remove($temporary);
        unset($GLOBALS['freepbx']);
        \FreePBX::setInstance(null);
    }
}
