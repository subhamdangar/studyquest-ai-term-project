"""True POST-to-background-worker integration, no manual processing clicks."""
import json,re,sys,time,requests
x=json.load(sys.stdin);s=requests.Session();base=x['base'];ep=base+'/local/studyquestai/adaptive_api.php'
r=s.get(base+'/login/index.php',timeout=15);token=re.search(r'name="logintoken"\s+value="([^"]+)"',r.text)
r=s.post(base+'/login/index.php',data={'username':x['username'],'password':x['password'],'logintoken':token.group(1) if token else ''},timeout=15)
assert 'logout.php' in r.text
r=s.get(base+'/local/studyquestai/adaptive.php',params={'courseid':x['cid'],'userid':x['uid'],'documentid':x['did'],'questions':5},timeout=20)
key=re.search(r'"sesskey":"([^"]+)"',r.text).group(1)
data={'action':'request','course_id':x['cid'],'user_id':x['uid'],'document_id':x['did'],'questions':5,'sesskey':key}
assert s.get(ep,params=data,timeout=15).status_code==405,'mutating GET rejected'
r=s.post(ep,json=data,timeout=25);assert r.status_code==200,r.text
job=r.json()['job_id']
for _ in range(25):
 r=s.get(ep,params={'course_id':x['cid'],'job_id':job},timeout=20);state=r.json()
 if state['status'] in ('ready','failed','insufficient_supply'):break
 time.sleep(1)
assert state['status']=='ready',state
assert state['provider_request_count']==0 and 'details' not in state,'bank-only safe status'
print('PASS HTTP request immediately dispatched durable CLI worker; ready without processing clicks or provider calls')
