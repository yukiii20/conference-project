const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
const category={code:'ticket_$RUN',name:'Synthetic Ticket Category',description:'Initial description',is_active:true,display_order:5}

export default [{name:'registration category management and manual daily check-in',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'POST',path:conf+'/checkin/manual',as:'anonymous',body:{registration_id:'00000000-0000-4000-8000-000000000001'},expectStatus:401},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/registration-categories',as:'convenor',expectStatus:200,expectJson:{'categories.length':1,'categories.0.code':'general','categories.0.is_active':1}},
  {method:'POST',path:conf+'/registration-categories',as:'convenor',body:{...category,code:'x'},expectStatus:400},
  {method:'POST',path:'/api/auth/login',as:'author',body:{email:'contract-author-$RUN@example.com',password,role:'author',conference},expectStatus:200},
  {path:conf+'/registration-categories',as:'author',expectStatus:200},
  {method:'POST',path:conf+'/registration-categories',as:'author',body:category,expectStatus:403},
  {method:'POST',path:conf+'/checkin/manual',as:'author',body:{registration_id:'00000000-0000-4000-8000-000000000001'},expectStatus:403},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {method:'POST',path:conf+'/registration-categories',as:'convenor',body:category,expectStatus:201,save:{category:'id'}},
  {method:'POST',path:conf+'/registration-categories',as:'convenor',body:category,expectStatus:400},
  {method:'PATCH',path:conf+'/registration-categories/{{category}}',as:'convenor',body:{...category,name:'Updated Ticket Category',description:'  Updated description  ',display_order:9},expectStatus:200,expectJson:{message:'Category updated.'}},
  {method:'PATCH',path:'/api/conferences/notif-$RUN-draft/registration-categories/{{category}}',as:'convenor',body:{...category,name:'Cross Conference'},expectStatus:403},
  {path:conf+'/registration-categories',as:'convenor',expectStatus:200,expectJson:{'categories.length':2,'categories.1.code':'ticket_$RUN','categories.1.name':'Updated Ticket Category','categories.1.description':'Updated description','categories.1.is_active':1,'categories.1.display_order':9}},
  {method:'PUT',path:conf+'/deadlines',as:'convenor',body:{deadlines:[{deadline_type:'registration',opens_at:new Date(Date.now()-3600000).toISOString(),closes_at:new Date(Date.now()+86400000).toISOString()}]},expectStatus:200},
  {method:'POST',path:'/api/auth/login',as:'author',body:{email:'contract-author-$RUN@example.com',password,role:'author',conference},expectStatus:200},
  {method:'POST',path:conf+'/register',as:'author',body:{category_id:'{{category}}'},expectStatus:201,generatedRegistrationNumber:true,save:{registration:'id'},expectJson:{status:'confirmed',amount_due:0,currency:'NPR'}},
  {method:'POST',path:conf+'/checkin/manual',as:'convenor',body:{registration_id:'{{registration}}',date:'2030-02-03'},expectStatus:200,expectJson:{full_name:'Contract Schedule Author'}},
  {method:'POST',path:conf+'/checkin/manual',as:'convenor',body:{registration_id:'{{registration}}',date:'2030-02-03'},expectStatus:409},
  {method:'POST',path:conf+'/checkin/manual',as:'convenor',body:{registration_id:'{{registration}}',date:'bad-date'},expectStatus:400},
  {method:'POST',path:conf+'/checkin/manual',as:'convenor',body:{registration_id:'00000000-0000-4000-8000-000000000001'},expectStatus:404},
]}]
