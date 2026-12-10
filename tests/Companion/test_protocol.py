import importlib.util
import json
import os
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('companion', Path(__file__).parents[2] / 'bin/codex-companion.py')
companion = importlib.util.module_from_spec(spec)
spec.loader.exec_module(companion)


class ProtocolTest(unittest.TestCase):
    def test_stdio_discovery_notifications_errors_and_cleanup(self):
        with tempfile.TemporaryDirectory() as directory:
            executable = Path(directory) / 'fake-codex'
            executable.write_text('''#!/usr/bin/env python3
import sys,json
for line in sys.stdin:
    message=json.loads(line)
    if 'id' not in message: continue
    method=message['method']
    if method=='initialize': result={'protocolVersion':'synthetic'}
    elif method=='config/read': result={'config':{'mcp_servers':{'youtrack':{},'other':{}}}}
    elif method=='model/list': result={'data':[{'id':'test-model','model':'test-model','displayName':'Test model'}],'nextCursor':None}
    elif method=='test/notification':
        print(json.dumps({'method':'item/completed','params':{'item':{'type':'agentMessage','text':'Factual result'}}}),flush=True)
        result={'ok':True}
    else:
        print(json.dumps({'id':message['id'],'error':{'message':'Authorization: Bearer synthetic-secret denied'}}),flush=True)
        continue
    print(json.dumps({'id':message['id'],'result':result}),flush=True)
''')
            executable.chmod(0o700)
            messages = []
            server = companion.AppServer(str(executable), messages.append)
            try:
                self.assertEqual(companion.READ_TOOLS, server.restrictions['mcp_servers.youtrack.enabled_tools'])
                self.assertFalse(server.restrictions['mcp_servers.other.enabled'])
                self.assertIn('get_issue_comments', companion.READ_TOOLS)
                self.assertIn('find_user', companion.READ_TOOLS)
                self.assertNotIn('add_issue_comment', companion.READ_TOOLS)
                self.assertEqual('test-model', server.request('model/list', {})['data'][0]['model'])
                self.assertTrue(server.request('test/notification', {})['ok'])
                self.assertEqual('Factual result', messages[0]['params']['item']['text'])
                with self.assertRaises(RuntimeError) as error:
                    server.request('unsupported', {})
                self.assertNotIn('synthetic-secret', str(error.exception))
                self.assertEqual({'api_key':'[redacted]','nested':['token=[redacted]']},companion.redact({'api_key':'secret','nested':['token=secret']}))
            finally:
                server.close()
            self.assertIsNotNone(server.process.poll())

    def test_cancel_completion_and_request_routing_without_an_ai_turn(self):
        class Server:
            restrictions = {}
            def __init__(self): self.sent=[]
            def send(self,message): self.sent.append(message)
        relay = companion.Companion.__new__(companion.Companion)
        relay.server = Server()
        relay.current = {'id':'run-test','thread_id':'thread-test','turn_id':'turn-test','workspace':'/tmp/workspace'}
        relay.progress=[]; relay.result=''; relay.pending=None; relay.finished=False; relay.progress_dirty=False
        records=[]
        relay.api = lambda endpoint,payload=None: records.append((endpoint,payload)) or {}
        relay.event({'method':'item/tool/requestUserInput','id':4,'params':{'threadId':'thread-test','questions':[{'id':'q','question':'Local role?'}]}})
        self.assertEqual('waiting',records[-1][1]['state'])
        self.assertEqual(4,relay.pending['id'])
        relay.event({'method':'item/agentMessage/delta','params':{'threadId':'unrelated','delta':'ignore'}})
        self.assertEqual('',relay.result)
        relay.event({'method':'item/agentMessage/delta','params':{'threadId':'thread-test','delta':'Partial'}})
        relay.event({'method':'item/completed','params':{'threadId':'thread-test','item':{'type':'agentMessage','phase':'final_answer','text':'Final'}}})
        relay.event({'method':'turn/completed','params':{'threadId':'thread-test','turn':{'status':'completed'}}})
        self.assertTrue(relay.finished)
        self.assertEqual('Final',records[-1][1]['result'])
        relay.finished=False
        relay.interrupt()
        self.assertEqual('turn/interrupt',relay.server.sent[-1]['method'])
        self.assertEqual('cancelled',records[-1][1]['state'])
        self.assertIsNone(relay.pending)

        calls=[]
        def request(method, parameters):
            calls.append((method,parameters))
            if method=='thread/start': return {'thread':{'id':'thread-fake','status':{'type':'idle'},'turns':[]}}
            if method=='mcpServerStatus/list': return {'data':[{'name':'youtrack','tools':{'get_issue':{}}}]}
            if method=='turn/start': return {'turn':{'id':'turn-fake'}}
            raise RuntimeError('Unexpected fake protocol method')
        relay.server.request=request
        relay.server.pump=lambda: relay.event({'method':'turn/completed','params':{'threadId':'thread-fake','turn':{'status':'completed'}}})
        relay.discover=lambda workspace: None
        relay.health={'models':[{'id':'codex-test'}]}
        relay.skill_paths={'qa-ticket':'/tmp/synthetic-skills/qa-ticket/SKILL.md'}
        relay.run({'id':'run-fake','model':'codex-test','purpose':'investigation','workspace':'/tmp/workspace','prompt':'Investigate locally.'})
        turn=next(parameters for method,parameters in calls if method=='turn/start')
        self.assertEqual('readOnly',turn['sandboxPolicy']['type'])
        self.assertEqual('skill',turn['input'][1]['type'])
        self.assertEqual('qa-ticket',turn['input'][1]['name'])
        self.assertTrue(turn['input'][0]['text'].startswith('$qa-ticket'))
        self.assertIsNone(relay.current)

        calls.clear()
        relay.skill_paths['product-desk-ai']='/tmp/synthetic-skills/product-desk-ai/SKILL.md'
        relay.model_efforts={'codex-test':['low','medium']}
        relay.server.restrictions={'mcp_servers.youtrack.enabled_tools':['get_issue'],'mcp_servers.other.enabled':False}
        relay.run({'id':'metadata-fake','model':'codex-test','purpose':'ticket_analysis','workspace':'/tmp/workspace','prompt':'Assess supplied evidence only.'})
        turn=next(parameters for method,parameters in calls if method=='turn/start')
        self.assertEqual('low',turn['effort'])
        self.assertEqual('product-desk-ai',turn['input'][1]['name'])
        start=next(parameters for method,parameters in calls if method=='thread/start')
        self.assertFalse(start['config']['mcp_servers.youtrack.enabled'])
        self.assertFalse(any(method=='mcpServerStatus/list' for method,parameters in calls))
        relay.current={'id':'usage','thread_id':'thread-fake'}
        for amount in [100,150]:
            relay.event({'method':'thread/tokenUsage/updated','params':{'threadId':'thread-fake','tokenUsage':{'total':{'inputTokens':amount,'cachedInputTokens':20,'outputTokens':10}}}})
        self.assertEqual(1,len([entry for entry in relay.progress if entry.startswith('[tokens:thread]')]))
        self.assertIn('input=150',relay.progress[-1])
        relay.current=None

        calls.clear()
        relay.run({'id':'qa-effort','model':'codex-test','purpose':'investigation','workspace':'/tmp/workspace','prompt':'Verify required local checks.'})
        self.assertEqual('medium',next(parameters for method,parameters in calls if method=='turn/start')['effort'])
        calls.clear()
        relay.run({'id':'over-budget','model':'codex-test','purpose':'ticket_analysis','workspace':'/tmp/workspace','prompt':'x'*56001})
        self.assertFalse(any(method=='turn/start' for method,parameters in calls))
        self.assertIn('AI_CONTEXT_BUDGET',records[-1][1]['error'])

        relay.finished=False
        relay.current={'id':'resolved-request','thread_id':'thread-test'}
        relay.pending={'id':22,'method':'item/tool/requestUserInput','params':{}}
        relay.event({'method':'serverRequest/resolved','params':{'threadId':'thread-test','requestId':22}})
        self.assertIsNone(relay.pending)
        self.assertEqual('running',records[-1][1]['state'])
        calls.clear()
        def active_request(method,parameters):
            calls.append((method,parameters))
            if method=='thread/resume': return {'thread':{'id':'active-thread','status':{'type':'active'},'turns':[]}}
            raise RuntimeError('An active conversation must not start another turn')
        relay.server.request=active_request
        relay.run({'id':'active-run','model':'codex-test','purpose':'investigation','workspace':'/tmp/workspace','thread_id':'active-thread','prompt':'Continue only after reconciliation.'})
        self.assertEqual('interrupted',records[-1][1]['state'])
        self.assertIn('active turn',records[-1][1]['error'])
        self.assertEqual(['thread/resume'],[method for method,parameters in calls])
