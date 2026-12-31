"""Static checks and independent fixture verification when PHP is unavailable.
These checks do not execute the PHP compiler or reader."""
import hashlib
import json
import re
import unittest
import xml.etree.ElementTree as ET
from pathlib import Path

ROOT=Path(__file__).resolve().parents[1]
RULES=json.loads((ROOT/'collectors/rules.json').read_text())
COLUMNS={
 'modules':{'modulename','version','enabled'},'admin':{'variable','value'},
 'users':{'extension','name','outboundcid','voicemail'},'devices':{'id','tech','user','devicetype','emergency_cid','hint_override'},
 'incoming':{'extension','cidnum','destination','description'},
 'outbound_routes':{'route_id','name','outcid','outcid_mode','emergency_route','intracompany_route','mohclass','dest','time_mode','timezone','notification_on'},
 'outbound_route_sequence':{'route_id','seq'},
 'outbound_route_patterns':{'route_id','match_pattern_prefix','match_pattern_pass','match_cid','prepend_digits'},
 'outbound_route_trunks':{'route_id','trunk_id','seq'},
 'ringgroups':{'grpnum','description','strategy','grptime','grppre','grplist','annmsg_id','postdest','alertinfo','remotealert_id','needsconf','toolate_id','ringing','cwignore','cfignore','cpickup','recording','progress','elsewhere','rvolume'},
 'ivr_details':{'id','name','announcement'},'ivr_entries':{'ivr_id','selection','dest'},
 'queues_config':{'extension','descr','grppre','alertinfo','ringing','maxwait','ivr_id','dest','cwignore','queuewait','use_queue_context','togglehint','qnoanswer','callconfirm','callconfirm_id','qregex','agentannounce_id','joinannounce_id','monitor_type','monitor_heard','monitor_spoken','callback_id'},
 'announcement':{'description','recording_id','allow_skip','post_dest','return_ivr','noanswer','repeat_msg'},
 'timeconditions':{'displayname','time','truegoto','falsegoto','deptname','generate_hint','invert_hint','priority','timezone','mode','calendar_id','calendar_group_id'},
 'timegroups_details':{'timegroupid','description'},'timegroups_groups':{'timegroupid','time'},
 'recordings':{'id','displayname','filename','description','fcode','fcode_lang'},
 'trunks':{'trunkid','name','tech','disabled','outcid','keepcid','maxchans','dialoutprefix','continue'},
}
def canonical(value):
    return json.dumps(value,ensure_ascii=False,separators=(',',':'))
class RegistryContract(unittest.TestCase):
    def test_allowlisted_columns(self):
        for name,rule in RULES['sections'].items():
            self.assertIn(rule['table'], COLUMNS)
            for field in rule['fields'].values():
                table,column=field.split('.')
                self.assertIn(column,COLUMNS[table],name)
                self.assertNotRegex(column,r'password|secret|token|key')
    def test_scope_manifests(self):
        for key,names in RULES['profiles'].items():
            self.assertEqual(len(names),len(set(names)))
            self.assertTrue(set(names).issubset(RULES['sections']))
        self.assertEqual(set(RULES['profiles']['extensions']),{'framework','pending_reload','extensions','devices'})
        self.assertEqual(set(RULES['profiles']['ringgroups']),{'framework','pending_reload','ringgroups'})
        self.assertEqual(set(RULES['profiles']['ivr']),{'framework','pending_reload','ivrs','ivr_entries'})
        self.assertEqual(RULES['sections']['ivr_entries']['joins'],[{'table':'ivr_details','left':'ivr_entries.ivr_id','right':'ivr_details.id'}])
        self.assertEqual(set(RULES['profiles']['queues']),{'framework','pending_reload','queues'})
        self.assertEqual(list(RULES['sections']['queues']['fields'].values()),[
            'queues_config.extension','queues_config.descr','queues_config.grppre','queues_config.alertinfo',
            'queues_config.ringing','queues_config.maxwait','queues_config.ivr_id','queues_config.dest',
            'queues_config.cwignore','queues_config.queuewait','queues_config.use_queue_context','queues_config.togglehint',
            'queues_config.qnoanswer','queues_config.callconfirm','queues_config.callconfirm_id','queues_config.qregex',
            'queues_config.agentannounce_id','queues_config.joinannounce_id','queues_config.monitor_type',
            'queues_config.monitor_heard','queues_config.monitor_spoken','queues_config.callback_id'])
        self.assertNotIn('password',RULES['sections']['queues']['fields'])
        self.assertEqual(set(RULES['profiles']['announcements']),{'framework','pending_reload','announcements'})
        self.assertEqual(list(RULES['sections']['announcements']['fields'].values()),[
            'announcement.description','announcement.recording_id','announcement.allow_skip',
            'announcement.post_dest','announcement.return_ivr','announcement.noanswer','announcement.repeat_msg'])
        self.assertNotIn('announcement_id',RULES['sections']['announcements']['fields'])
        self.assertEqual(set(RULES['profiles']['timeconditions']),{'framework','pending_reload','timeconditions','timegroups','timegroup_rules'})
        self.assertEqual(list(RULES['sections']['timeconditions']['fields'].values()),[
            'timeconditions.displayname','timeconditions.time','timeconditions.truegoto','timeconditions.falsegoto',
            'timeconditions.deptname','timeconditions.generate_hint','timeconditions.invert_hint','timeconditions.priority',
            'timeconditions.timezone','timeconditions.mode','timeconditions.calendar_id','timeconditions.calendar_group_id'])
        self.assertNotIn('timeconditions_id',RULES['sections']['timeconditions']['fields'])
        self.assertNotIn('fcc_password',RULES['sections']['timeconditions']['fields'])
        self.assertEqual(RULES['sections']['timegroup_rules']['joins'],[
            {'table':'timegroups_details','left':'timegroups_groups.timegroupid','right':'timegroups_details.timegroupid'}])
        self.assertEqual(set(RULES['profiles']['recordings']),{'framework','pending_reload','recordings'})
        self.assertEqual(list(RULES['sections']['recordings']['fields'].values()),[
            'recordings.displayname','recordings.filename','recordings.description','recordings.fcode','recordings.fcode_lang'])
        self.assertEqual(RULES['sections']['recordings']['filter'],'recordings_exclude_native_placeholder')
        self.assertNotIn('id',RULES['sections']['recordings']['fields'])
        self.assertNotIn('fcode_pass',RULES['sections']['recordings']['fields'])
        self.assertEqual(RULES['sections']['recordings']['filter'],'recordings_exclude_native_placeholder')
        self.assertEqual(set(RULES['profiles']['recording_ids']),{'framework','pending_reload','recording_ids'})
        self.assertEqual(list(RULES['sections']['recording_ids']['fields'].values()),[
            'recordings.id','recordings.displayname'])
        self.assertNotIn('fcode_pass',RULES['sections']['recording_ids']['fields'])
    def test_fixtures_reproduce_hashes(self):
        for path in (ROOT/'tests/fixtures').glob('*.json'):
            data=json.loads(path.read_text())
            self.assertEqual(data['schema'],2)
            self.assertEqual(set(data['sections']),set(RULES['profiles'][data['profile']]))
            for name,records in data['sections'].items():
                self.assertTrue(all(len(row)==len(RULES['sections'][name]['fields']) for row in records),name)
                expected=hashlib.sha256(canonical(sorted(records,key=canonical)).encode()).hexdigest()
                self.assertEqual(expected,data['hashes'][name])
    def test_candidate_platform_metadata(self):
        tree=ET.parse(ROOT/'module.xml')
        self.assertEqual({v.text for v in tree.findall('./supported/version')},{'16.0','17.0'})
        self.assertEqual(tree.findtext('./depends/phpversion'),'7.4.0')
        self.assertEqual(tree.findtext('./category'),'Admin')
    def test_no_php8_only_constructs_in_runtime(self):
        for path in ROOT.rglob('*.php'):
            if 'tests' in path.parts: continue
            text=path.read_text()
            self.assertNotRegex(text,r'\breadonly\s+\$|\bmatch\s*\(|\barray_is_list\s*\(|\bstr_starts_with\s*\(',str(path))
    def test_collector_guard_and_limits(self):
        text=(ROOT/'collectors/collect.php').read_text()
        self.assertIn('READ ONLY',text)
        self.assertIn('ROLLBACK',text)
        self.assertIn('Target drift since plan',text)
        self.assertIn('ORCHESTRATOR_CAPTURE_MAX_BYTES',text)
        self.assertNotIn('eval(',text)
        self.assertNotRegex(text,r"\b(INSERT INTO|DELETE FROM|UPDATE users|DROP TABLE|TRUNCATE TABLE)\b")
if __name__=='__main__': unittest.main()
