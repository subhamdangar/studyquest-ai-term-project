"""HTTP integration checks, not browser or visual verification. Isolated fixture credentials via stdin."""
import json, re, sys, requests
x=json.load(sys.stdin)
s=requests.Session();base=x['base']
r=s.get(base+'/login/index.php',timeout=20);r.raise_for_status()
m=re.search(r'name="logintoken"\s+value="([^"]+)"',r.text)
r=s.post(base+'/login/index.php',data={'anchor':'','username':x['username'],'password':x['password'],'logintoken':m.group(1) if m else ''},timeout=20)
assert 'logout.php' in r.text and 'loginerrormessage' not in r.text,'fixture HTTP login'
r=s.get(base+'/local/studyquestai/recommendations.php',params={'courseid':x['cid'],'userid':x['uid'],'documentid':x['did']},timeout=20)
assert ('StudyQuest Recommendation Analytics' if x['teacher'] else 'My Recommended Learning Plan') in r.text,'page title'
assert 'Resume your existing assessment' in r.text and 'Composition preview' in r.text and 'Fatal error' not in r.text,'rendered workflow and allocation'
if x['teacher']:
 data={'course_id':x['cid'],'user_id':x['uid'],'document_id':x['did'],'action':'rebuild'}
 endpoint=base+'/local/studyquestai/recommendation_api.php'
 assert s.post(endpoint,json=data,timeout=20).status_code==403,'HTTP missing CSRF'
 m=re.search(r'"sesskey":"([^"]+)"',r.text)
 assert m,'session CSRF token present'
 data['sesskey']=m.group(1)
 result=s.post(endpoint,json=data,timeout=20)
 assert result.status_code==200,'HTTP valid CSRF'
print('PASS authenticated HTTP page and session checks')
