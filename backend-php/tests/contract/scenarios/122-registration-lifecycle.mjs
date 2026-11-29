const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
const open={deadline_type:'registration',opens_at:new Date(Date.now()-3600000).toISOString(),closes_at:new Date(Date.now()+86400000).toISOString()}
const invalidQrExpiry=Math.floor(Date.now()/1000)+3600
export default [{name:'self cancellation, organiser confirm/cancel, and signed registration QR behavior',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'DELETE',path:conf+'/my-registration',as:'anonymous',expectStatus:401},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/registration-categories/public',as:'convenor',expectStatus:200,save:{category:'categories.0.id'}},
  {method:'PUT',path:conf+'/deadlines',as:'convenor',body:{deadlines:[open]},expectStatus:200},
  {method:'POST',path:'/api/auth/login',as:'author',body:{email:'contract-author-$RUN@example.com',password,role:'author',conference},expectStatus:200},
  {method:'POST',path:conf+'/register',as:'author',body:{category_id:'{{category}}'},expectStatus:201,save:{selfRegistration:'id'},expectJson:{status:'confirmed',amount_due:0}},
  {method:'DELETE',path:conf+'/my-registration',as:'author',expectStatus:200,expectJson:{message:'Registration cancelled.'}},
  {method:'DELETE',path:conf+'/my-registration',as:'author',expectStatus:404},
  {path:conf+'/registrations/search?q=Contract%20pending%20Attendee',as:'convenor',expectStatus:200,expectJson:{'registrations.length':1,'registrations.0.full_name':'Contract pending Attendee','registrations.0.status':'pending'},save:{pendingRegistration:'registrations.0.id'}},
  {path:conf+'/registrations/search?q=Contract%20confirmed%20Attendee',as:'convenor',expectStatus:200,expectJson:{'registrations.length':1,'registrations.0.full_name':'Contract confirmed Attendee','registrations.0.status':'confirmed'},save:{confirmedRegistration:'registrations.0.id'}},
  {method:'POST',path:'/api/auth/login',as:'author',body:{email:'contract-author-$RUN@example.com',password,role:'author',conference},expectStatus:200},
  {method:'PATCH',path:conf+'/registrations/{{pendingRegistration}}/confirm',as:'author',expectStatus:403},
  {method:'DELETE',path:conf+'/registrations/{{confirmedRegistration}}',as:'author',expectStatus:403},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {method:'PATCH',path:conf+'/registrations/{{pendingRegistration}}/confirm',as:'convenor',expectStatus:200,expectJson:{message:'Registration confirmed.'}},
  {method:'PATCH',path:conf+'/registrations/{{pendingRegistration}}/confirm',as:'convenor',expectStatus:409},
  {path:conf+'/registrations/{{pendingRegistration}}/ticket-qr.png?expires='+invalidQrExpiry+'&sig=invalid',expectStatus:404},
  {method:'DELETE',path:conf+'/registrations/{{confirmedRegistration}}',as:'convenor',expectStatus:200,expectJson:{message:'Registration cancelled.'}},
  {method:'DELETE',path:conf+'/registrations/{{confirmedRegistration}}',as:'convenor',expectStatus:409},
  {method:'PATCH',path:'/api/conferences/notif-$RUN-draft/registrations/{{pendingRegistration}}/confirm',as:'convenor',expectStatus:403},
  {method:'DELETE',path:conf+'/registrations/00000000-0000-4000-8000-000000000001',as:'convenor',expectStatus:404},
]}]
