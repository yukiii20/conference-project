const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
export default [{name:'certificate release gate, notification idempotency and recipient visibility',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {method:'POST',path:'/api/auth/login',as:'staff',body:{email:'e2e-staff@example.com',password,role:'staff',conference},expectStatus:200},
  {path:conf+'/my-certificates',as:'staff',expectStatus:200,expectJson:{'certificates.length':0}},
  {method:'POST',path:conf+'/certificates/release-now',as:'unauthenticated',expectStatus:401},
  {method:'POST',path:conf+'/certificates/release-now',as:'staff',expectStatus:403},
  {method:'POST',path:'/api/conferences/notif-$RUN-draft/certificates/release-now',as:'convenor',expectStatus:403},
  {method:'POST',path:conf+'/certificates/release-now',as:'convenor',expectStatus:200,expectJson:{message:'Certificates released.',released:1}},
  {method:'POST',path:conf+'/certificates/release-now',as:'convenor',expectStatus:200,expectJson:{message:'Certificates released.',released:0}},
  {path:conf+'/my-certificates',as:'staff',expectStatus:200,expectJson:{'certificates.length':1,'certificates.0.status':'issued'}},
  {path:'/api/verify/$RUNxxxxxxxxxxxxxxxx',as:'anonymous',expectStatus:200,expectJson:{'result.valid':true,'result.downloadable':true,'result.status':'issued'}},
]}]
