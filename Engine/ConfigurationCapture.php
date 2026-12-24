<?php
declare(strict_types=1);

namespace FreePBX\modules\Orchestrator\Engine;

final class ConfigurationCapture
{
    private CommandCompiler $compiler;
    public function __construct(CommandCompiler $compiler) { $this->compiler=$compiler; }

    private static function isList(array $values): bool {
        return $values===[] || array_keys($values)===range(0,count($values)-1);
    }

    public function parse(string $input): array
    {
        if (strlen($input)>CommandCompiler::MAX_BYTES) { throw new \InvalidArgumentException('Configuration capture exceeds 2 MB.'); }
        $decoded=json_decode($input,false,16,JSON_THROW_ON_ERROR);
        if (!($decoded instanceof \stdClass) || !(($decoded->sections??null) instanceof \stdClass)) {
            throw new \InvalidArgumentException('Configuration capture and sections must be JSON objects.');
        }
        $data=(array)$decoded;
        $data['sections']=(array)$decoded->sections;
        if (($decoded->hashes??null) instanceof \stdClass) { $data['hashes']=(array)$decoded->hashes; }
        if (!is_array($data) || array_diff(array_keys($data),['schema','platform','profile','source','captured_at','database_family','sections','hashes'])) {
            throw new \InvalidArgumentException('Unrecognised configuration capture fields.');
        }
        $rules=$this->compiler->rules();
        if (($data['schema']??null)!==2 || ($data['platform']??null)!==$rules['platform']
            || ($data['database_family']??null)!=='MariaDB'
            || !is_string($data['profile']??null) || !isset($rules['profiles'][$data['profile']])
            || !is_string($data['source']??null) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$/D',$data['source'])
            || !is_string($data['captured_at']??null) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D',$data['captured_at'])
            || !is_array($data['sections']??null)) {
            throw new \InvalidArgumentException('Missing or unsupported configuration capture metadata.');
        }
        $timestamp=new \DateTimeImmutable($data['captured_at']);
        $dateErrors=\DateTimeImmutable::getLastErrors();
        if (is_array($dateErrors) && ($dateErrors['warning_count'] || $dateErrors['error_count'])) { throw new \InvalidArgumentException('Invalid capture date.'); }
        $selected=array_flip($rules['profiles'][$data['profile']]);
        if (array_diff_key($selected,$data['sections']) || array_diff_key($data['sections'],$selected)) {
            throw new \InvalidArgumentException('Configuration capture does not contain exactly its declared profile.');
        }
        $normalised=[]; $hashes=[];
        foreach ($rules['sections'] as $name=>$rule) {
            if (!isset($selected[$name])) { continue; }
            $rows=$data['sections'][$name];
            if (!is_array($rows) || !self::isList($rows) || count($rows)>$rule['maximum']) { throw new \InvalidArgumentException('Invalid capture section: '.$name); }
            foreach ($rows as $record) {
                if (!is_array($record) || !self::isList($record) || count($record)!==count($rule['fields'])) {
                    throw new \InvalidArgumentException('Invalid capture record: '.$name);
                }
                foreach ($record as $value) {
                    if ($value!==null && (!is_string($value) || strlen($value)>8192)) { throw new \InvalidArgumentException('Invalid capture record value: '.$name); }
                }
            }
            usort($rows,static function(array $a,array $b):int { return strcmp(self::encode($a),self::encode($b)); });
            $normalised[$name]=$rows;
            $hashes[$name]=hash('sha256',self::encode($rows));
        }
        if (count($normalised['framework'])!==1 || !preg_match('/^(16|17)\.\d+(?:\.\d+)*$/D',$normalised['framework'][0][0]??'')) {
            throw new \InvalidArgumentException('Unsupported FreePBX version.');
        }
        // Require the collector's integrity manifest. Never substitute recomputed
        // hashes for a missing manifest; recomputation only verifies the supplied data.
        if (!array_key_exists('hashes',$data)) { throw new \InvalidArgumentException('Configuration capture is missing its SHA-256 manifest.'); }
        {
            if (!is_array($data['hashes']) || array_diff_key($data['hashes'],$hashes) || array_diff_key($hashes,$data['hashes'])) {
                throw new \InvalidArgumentException('Invalid hash manifest.');
            }
            foreach ($hashes as $name=>$hash) {
                if (!is_string($data['hashes'][$name]) || !hash_equals($hash,$data['hashes'][$name])) {
                    throw new \InvalidArgumentException('Configuration capture hash mismatch: '.$name);
                }
            }
        }
        $result=['schema'=>2,'platform'=>$data['platform'],'profile'=>$data['profile'],'source'=>$data['source'],
            'captured_at'=>$data['captured_at'],'database_family'=>'MariaDB','sections'=>$normalised,'hashes'=>$hashes];
        if (strlen(self::encode($result))>CommandCompiler::MAX_BYTES) { throw new \InvalidArgumentException('Normalised configuration capture exceeds 2 MB.'); }
        return $result;
    }

    public function subset(string $input,string $profile): array {
        $capture=$this->parse($input);
        $profiles=$this->compiler->profiles();
        if (!isset($profiles[$profile])) { throw new \InvalidArgumentException('Unknown export profile.'); }
        $needed=array_flip($profiles[$profile]);
        if (array_diff_key($needed,$capture['sections'])) { throw new \InvalidArgumentException('Source capture lacks the requested sections.'); }
        $capture['profile']=$profile;
        $capture['sections']=array_intersect_key($capture['sections'],$needed);
        $capture['hashes']=array_intersect_key($capture['hashes'],$needed);
        return $this->parse(self::encode($capture));
    }

    public static function encode(array $data): string {
        return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }
}
