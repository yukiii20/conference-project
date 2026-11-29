const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
const png='iVBORw0KGgoAAAANSUhEUgAAAAgAAAAECAIAAAA8r+mnAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWMUSTnBgA0wYRUlSwIAe8ABSC7x21UAAAAASUVORK5CYII='
export default [{name:'organiser rejects a receipt and attendee reuploads',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/registrations/search?q=Contract%20pending%20Attendee',as:'convenor',expectStatus:200,save:{registration:'registrations.0.id'}},
  {method:'POST',path:'/api/auth/login',as:'attendee',body:{email:'contract-attendee-pending-$RUN@example.com',password,role:'attendee',conference},expectStatus:200},
  {method:'POST',path:conf+'/registrations/{{registration}}/reject',as:'attendee',body:{reason:'Please upload a clearer receipt.'},expectStatus:403},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {method:'POST',path:conf+'/registrations/{{registration}}/reject',as:'convenor',body:{reason:'Please upload a clearer receipt.'},expectStatus:409},
  {method:'POST',path:'/api/auth/login',as:'attendee',body:{email:'contract-attendee-pending-$RUN@example.com',password,role:'attendee',conference},expectStatus:200},
  {method:'POST',path:conf+'/my-registration/receipt',as:'attendee',expectStatus:201,fields:{amount:'12.50',paid_on:'2026-11-10',reference:'TXN-$RUN'},file:{base64:png,type:'image/png',name:'receipt.png'}},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {method:'POST',path:conf+'/registrations/{{registration}}/reject',as:'convenor',body:{reason:'x'},expectStatus:400},
  {method:'POST',path:'/api/conferences/notif-$RUN-draft/registrations/{{registration}}/reject',as:'convenor',body:{reason:'Please upload a clearer receipt.'},expectStatus:403},
  {method:'POST',path:conf+'/registrations/{{registration}}/reject',as:'convenor',body:{reason:'  <b>Please upload a clearer receipt.</b>  '},expectStatus:200,expectJson:{message:'Receipt rejected. The participant was emailed the reason.'}},
  {method:'POST',path:conf+'/registrations/{{registration}}/reject',as:'convenor',body:{reason:'Please upload a clearer receipt.'},expectStatus:409},
  {method:'POST',path:'/api/auth/login',as:'attendee',body:{email:'contract-attendee-pending-$RUN@example.com',password,role:'attendee',conference},expectStatus:200},
  {method:'POST',path:conf+'/my-registration/receipt',as:'attendee',expectStatus:201,fields:{amount:'12.50',paid_on:'2026-11-10',reference:'TXN-$RUN'},file:{base64:png,type:'image/png',name:'receipt.png'}},
  {path:conf+'/my-registration',as:'attendee',expectStatus:200,expectJson:{'registration.rejection_reason':null,'registration.rejected_at':null}},
]}]
