const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
const valid={subject:'Thank you',body_html:'<p>Thank you for attending.</p>',recipient_groups:['attendees_registered']}
export default [{name:'post-conference email authorization, validation and end-date gate',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/post-conference-email',as:'convenor',expectStatus:200,expectJson:{ended:false}},
  {method:'POST',path:conf+'/post-conference-email/send',as:'unauthenticated',body:valid,expectStatus:401},
  {method:'POST',path:conf+'/post-conference-email/send',as:'convenor',body:{...valid,subject:''},expectStatus:400},
  {method:'POST',path:'/api/conferences/notif-$RUN-draft/post-conference-email/send',as:'convenor',body:valid,expectStatus:403},
  {method:'POST',path:conf+'/post-conference-email/send',as:'convenor',body:valid,expectStatus:409,expectJson:{'error.message':'The post-conference email can be sent only after the conference has ended.'}},
  {path:conf+'/post-conference-email',as:'convenor',expectStatus:200,expectJson:{ended:false,'sent.length':0}},
]}]
