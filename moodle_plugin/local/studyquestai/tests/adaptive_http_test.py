"""Actual HTTP security/rendering; never a substitute for visual QA."""
import json,re,sys,requests
x=json.load(sys.stdin);s=requests.Session();base=x['base']
r=s.get(base+'/login/index.php',timeout=20);m=re.search(r'name="logintoken"\s+value="([^"]+)"',r.text)
r=s.post(base+'/login/index.php',data={'username':x['username'],'password':x['password'],'logintoken':m.group(1) if m else ''},timeout=20)
assert 'logout.php' in r.text,'fixture login'
params={'courseid':x['cid'],'userid':x['uid'],'documentid':x['did'],'jobid':x['jobid'],'questions':5}
r=s.get(base+'/local/studyquestai/adaptive.php',params=params,timeout=30)
assert r.status_code==200 and 'Start Adaptive Assessment' in r.text and 'Assessment history' in r.text,'adaptive page'
assert 'Fatal error' not in r.text and 'Authorized construction and provider audit' not in r.text,'student redaction'
m=re.search(r'"sesskey":"([^"]+)"',r.text);assert m,'sesskey'
ep=base+'/local/studyquestai/adaptive_api.php'
data={'course_id':x['cid'],'job_id':x['jobid'],'action':'status'}
r=s.post(ep,json=data,timeout=20);assert r.status_code==200 and 'details' not in r.json(),'status redaction'
for action in ['request','retry','configure']:
 r=s.post(ep,json=dict(data,action=action),timeout=20);assert r.status_code==403,'missing CSRF '+action
r=s.post(ep,json={'course_id':x['cid'],'action':'request','user_id':x['peerid'],'document_id':x['did'],'questions':5,'sesskey':m.group(1)},timeout=20)
assert r.status_code==403,'cross-student request'
r=s.get(base+'/mod/quiz/view.php',params={'id':x['peercmid']},timeout=20)
assert 'belongs to another student' in r.text or 'not available' in r.text.lower() or 'activity is currently hidden' in r.text.lower() or 'Forbidden' in r.text,'native peer quiz blocked'
print('PASS authenticated HTTP adaptive page, status redaction, CSRF, peer request and native access checks')

for value in [5.5,"5.5",True,999]:
 r=s.post(ep,json={'course_id':x['cid'],'action':'request','document_id':x['did'],'questions':value,'sesskey':m.group(1)},timeout=20)
 assert r.status_code==400,'invalid length rejected'
t=requests.Session();r=t.get(base+'/login/index.php',timeout=20);token=re.search(r'name="logintoken"\s+value="([^"]+)"',r.text)
r=t.post(base+'/login/index.php',data={'username':x['teacher_username'],'password':x['password'],'logintoken':token.group(1)},timeout=20)
r=t.get(base+'/local/studyquestai/adaptive.php',params=params,timeout=30)
open('/tmp/sq12_teacher.html','w').write(r.text)
assert r.status_code==200 and 'Construction audit' in r.text and 'Existing bank selected' in r.text and 'Course adaptive assessment policy' in r.text,'teacher audit'
assert 'Fatal error' not in r.text and 'Exception' not in r.text,'teacher render'
r=t.get(ep,params={'course_id':x['cid'],'job_id':x['jobid']},timeout=20)
assert 'details' in r.json(),'teacher authorized details'
print('PASS teacher construction analytics and invalid question-length rejection')

bank=base+'/local/studyquestai/question_bank_api.php'
params={'action':'query','course_id':x['cid'],'document_id':x['did'],'limit':100}
student_rows=s.get(bank,params=params,timeout=20).json()['questions']
teacher_rows=t.get(bank,params=params,timeout=20).json()['questions']
assert any('question' not in q and 'options' not in q for q in student_rows)
assert any('question' in q for q in student_rows)
assert all('question' in q for q in teacher_rows)
print('PASS unassigned bank stems withheld from students; assigned stems and teacher access preserved')
