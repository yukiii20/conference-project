const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
export default [{name:'organiser bulk registration confirmation',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'POST',path:'/api/auth/login',as:'author',body:{email:'contract-author-$RUN@example.com',password,role:'author',conference},expectStatus:200},
  {method:'POST',path:conf+'/registrations/bulk-confirm',as:'author',body:{registration_ids:[]},expectStatus:403},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/registrations/search?q=Contract%20pending%20Attendee',as:'convenor',expectStatus:200,save:{pending:'registrations.0.id'}},
  {path:conf+'/registrations/search?q=Contract%20confirmed%20Attendee',as:'convenor',expectStatus:200,save:{confirmed:'registrations.0.id'}},
  {method:'POST',path:conf+'/registrations/bulk-confirm',as:'convenor',body:{registration_ids:['{{pending}}','{{pending}}','{{confirmed}}']},expectStatus:200,expectJson:{confirmed:1,'failed.length':1,'failed.0.message':'Only a pending registration can be confirmed.'}},
  {method:'POST',path:conf+'/registrations/bulk-confirm',as:'convenor',body:{registration_ids:['{{pending}}']},expectStatus:200,expectJson:{confirmed:0,'failed.length':1,'failed.0.message':'Only a pending registration can be confirmed.'}},
  {method:'POST',path:conf+'/registrations/bulk-confirm',as:'convenor',body:{registration_ids:[]},expectStatus:400},
  {method:'POST',path:'/api/conferences/notif-$RUN-draft/registrations/bulk-confirm',as:'convenor',body:{registration_ids:['{{pending}}']},expectStatus:403},
]}]
