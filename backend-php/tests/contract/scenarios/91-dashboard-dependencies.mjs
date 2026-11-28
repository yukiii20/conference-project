const password='Str0ng!Pass1',conference='notif-$RUN-open',conf='/api/conferences/{{conf}}'
export default [{name:'conference dashboard browser dependencies',steps:[
  {path:'/api/conferences/notif-$RUN-open',save:{conf:'conference.id'},expectStatus:200},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/dashboard',as:'convenor',expectStatus:200},
  {path:conf+'/analytics?from=2026-10-30&to=2026-11-28',as:'convenor',expectStatus:200},
  {path:conf+'/activity-log?page=1',as:'convenor',expectStatus:200},
  {path:conf+'/post-conference-email',as:'convenor',expectStatus:200},
  {path:conf+'/my-registration',as:'convenor',expectStatus:200},
  {path:'/api/me/feedback',as:'convenor',expectStatus:200},
  {path:conf+'/analytics?from=not-a-date',as:'convenor',expectStatus:400},
  {path:conf+'/activity-log?page=0',as:'convenor',expectStatus:400},
  {path:conf+'/dashboard',as:'unauthenticated',expectStatus:401},
  {path:conf+'/analytics?from=2026-10-30&to=2026-11-28',as:'unauthenticated',expectStatus:401},
  {path:conf+'/activity-log?page=1',as:'unauthenticated',expectStatus:401},
  {path:conf+'/post-conference-email',as:'unauthenticated',expectStatus:401},
  {path:conf+'/my-registration',as:'unauthenticated',expectStatus:401},
  {path:'/api/me/feedback',as:'unauthenticated',expectStatus:401},
]}]
