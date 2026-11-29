const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
export default [{name:'certificate eligibility preview and issued-key count',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/certificates/preview?type=staff',as:'unauthenticated',expectStatus:401},
  {path:conf+'/certificates/preview',as:'convenor',expectStatus:400,expectJson:{'error.message':'Choose a valid certificate type.'}},
  {path:conf+'/certificates/preview?type=bad',as:'convenor',expectStatus:400,expectJson:{'error.message':'Choose a valid certificate type.'}},
  {path:conf+'/certificates/preview?type=staff',as:'convenor',expectStatus:200,expectJson:{eligible:2,already_issued:1,new:0}},
  {path:conf+'/certificates/preview?type=presentation',as:'convenor',expectStatus:200,expectJson:{eligible:0,already_issued:0,new:0}},
  {path:'/api/conferences/notif-$RUN-draft/certificates/preview?type=staff',as:'convenor',expectStatus:403},
]}]
