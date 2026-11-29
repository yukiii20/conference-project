const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
const base={certificate_type:'participation',name:'Synthetic certificate template'}
export default [{name:'certificate template scope, defaults, activation and audit input',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/certificate-templates',as:'convenor',expectStatus:200,expectJson:{'templates.length':0}},
  {method:'POST',path:conf+'/certificate-templates',as:'unauthenticated',body:base,expectStatus:401},
  {method:'POST',path:conf+'/certificate-templates',as:'convenor',body:{...base,layout:{name:{color:'red'}}},expectStatus:400},
  {method:'POST',path:conf+'/certificate-templates',as:'convenor',body:base,expectStatus:201,save:{first:'id'}},
  {method:'POST',path:conf+'/certificate-templates',as:'convenor',body:{...base,name:'Active second template',layout:{name:{y:'321',font_size:'55'}}},expectStatus:201,save:{second:'id'}},
  {path:conf+'/certificate-templates',as:'convenor',expectStatus:200,expectJson:{'templates.length':2}},
  {method:'PATCH',path:conf+'/certificate-templates/{{second}}',as:'convenor',body:{...base,name:'Updated second template',is_active:false,signatories:[{name:'Synthetic Signer',title:'Chair',signature_path:null}]},expectStatus:200,expectJson:{message:'Template updated.'}},
  {method:'PATCH',path:conf+'/certificate-templates/{{first}}',as:'convenor',body:base,expectStatus:200},
  {method:'PATCH',path:conf+'/certificate-templates/00000000-0000-4000-8000-000000000001',as:'convenor',body:base,expectStatus:404},
  {path:conf+'/certificate-templates',as:'convenor',expectStatus:200,expectJson:{'templates.length':2}},
  {method:'POST',path:'/api/conferences/notif-$RUN-draft/certificate-templates',as:'convenor',body:base,expectStatus:403},
  {method:'PATCH',path:'/api/conferences/notif-$RUN-draft/certificate-templates/{{second}}',as:'convenor',body:base,expectStatus:403},
]}]
