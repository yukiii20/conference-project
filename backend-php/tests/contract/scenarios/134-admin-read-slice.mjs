const password='Str0ng!Pass1'
export default [{name:'read-only platform admin conference statistics and administrator list',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conferenceId:'conference.id'}},
  {path:'/api/admin/admins',as:'anonymous',expectStatus:401},
  {path:'/api/admin/conferences/{{conferenceId}}/stats',as:'anonymous',expectStatus:401},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference:'notif-$RUN-open'},expectStatus:200},
  {path:'/api/admin/admins',as:'convenor',expectStatus:403},
  {path:'/api/admin/conferences/{{conferenceId}}/stats',as:'convenor',expectStatus:403},
  {method:'POST',path:'/api/auth/admin-login',as:'admin',body:{email:'e2e-admin@example.com',password},expectStatus:200},
  {path:'/api/admin/conferences?query=notif-$RUN-open',as:'admin',expectStatus:200,expectJson:{'conferences.length':1,'conferences.0.status':'submission_open','conferences.0.submission_count':0,'conferences.0.registration_count':0}},
  {path:'/api/admin/conferences?archived=bad',as:'admin',expectStatus:400},
  {path:'/api/admin/conferences/{{conferenceId}}/stats',as:'admin',expectStatus:200,expectJson:{submissions_by_status:[],registrations_by_status:[],members_by_role:[{role_code:'convenor',count:1}]}},
  {path:'/api/admin/conferences/00000000-0000-4000-8000-000000000000/stats',as:'admin',expectStatus:404},
  {method:'POST',path:'/api/admin/conferences/{{conferenceId}}/view-as',as:'anonymous',expectStatus:401},
  {method:'POST',path:'/api/admin/conferences/{{conferenceId}}/view-as',as:'convenor',expectStatus:403},
  {method:'POST',path:'/api/admin/conferences/00000000-0000-4000-8000-000000000000/view-as',as:'admin',expectStatus:404},
  {method:'POST',path:'/api/admin/conferences/{{conferenceId}}/view-as',as:'admin',expectStatus:200,expectJson:{slug:'notif-$RUN-open'}},
  {path:'/api/admin/admins',as:'admin',expectStatus:200},
]}]
