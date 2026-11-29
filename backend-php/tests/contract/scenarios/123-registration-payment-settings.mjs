const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
export default [{name:'payment instructions and public payment info',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/payment-settings',as:'convenor',expectStatus:200,expectJson:{payment_instructions:null,has_qr:false}},
  {method:'POST',path:'/api/auth/login',as:'author',body:{email:'contract-author-$RUN@example.com',password,role:'author',conference},expectStatus:200},
  {path:conf+'/payment-settings',as:'author',expectStatus:403},
  {method:'PUT',path:conf+'/payment-settings',as:'author',body:{payment_instructions:'unauthorized update'},expectStatus:403},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {method:'PUT',path:conf+'/payment-settings',as:'convenor',body:{payment_instructions:'  <p>Pay by bank transfer</p>  '},expectStatus:200,expectJson:{message:'Payment instructions saved.'}},
  {path:conf+'/payment-settings',as:'convenor',expectStatus:200,expectJson:{payment_instructions:'Pay by bank transfer',has_qr:false}},
  {path:conf+'/payment-info/public',expectStatus:200,expectJson:{payment_instructions:'Pay by bank transfer',has_qr:false}},
  {path:conf+'/payment-info/qr',expectStatus:404},
  {path:'/api/conferences/notif-$RUN-draft/payment-info/public',expectStatus:404},
  {method:'PUT',path:conf+'/payment-settings',as:'convenor',body:{payment_instructions:'x'.repeat(5001)},expectStatus:400},
]}]
