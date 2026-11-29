const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
const png='iVBORw0KGgoAAAANSUhEUgAAAAgAAAAECAIAAAA8r+mnAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWMUSTnBgA0wYRUlSwIAe8ABSC7x21UAAAAASUVORK5CYII='
export default [{name:'private payment receipt upload and retrieval',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/registrations/search?q=Contract%20pending%20Attendee',as:'convenor',expectStatus:200,save:{registration:'registrations.0.id'},expectJson:{'registrations.0.full_name':'Contract pending Attendee'}},
  {method:'POST',path:'/api/auth/login',as:'attendee',body:{email:'contract-attendee-pending-$RUN@example.com',password,role:'attendee',conference},expectStatus:200},
  {path:conf+'/my-registration/receipt',as:'attendee',expectStatus:404},
  {method:'POST',path:conf+'/my-registration/receipt',as:'attendee',expectStatus:400,fields:{amount:'12.50',paid_on:'2026-11-10',reference:'TXN-$RUN'},file:{base64:Buffer.from('not an image').toString('base64'),type:'image/png',name:'bad.png'}},
  {method:'POST',path:conf+'/my-registration/receipt',as:'attendee',expectStatus:201,expectJson:{message:'Receipt uploaded. The organisers will confirm your registration.'},fields:{amount:'12.50',paid_on:'2026-11-10',reference:'TXN-$RUN'},file:{base64:png,type:'image/png',name:'receipt.png'}},
  {path:conf+'/my-registration/receipt',as:'attendee',expectStatus:200},
  {path:conf+'/registrations/{{registration}}/receipt',as:'attendee',expectStatus:403},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/registrations/{{registration}}/receipt',as:'convenor',expectStatus:200},
  {path:'/api/conferences/notif-$RUN-draft/registrations/{{registration}}/receipt',as:'convenor',expectStatus:403},
]}]
