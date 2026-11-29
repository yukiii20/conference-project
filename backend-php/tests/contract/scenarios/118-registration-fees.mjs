const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
const from='2020-01-01T00:00:00.000Z', until='2099-01-01T00:00:00.000Z'
const input={fee_type:'early_bird',amount:99.999,currency:'npr',valid_from:from,valid_until:until,is_active:true}

export default [{name:'registration price windows, transaction audit and used-price retention',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {path:conf+'/registration-categories/'+ '00000000-0000-4000-8000-000000000000' +'/fees',as:'anonymous',method:'POST',body:input,expectStatus:401},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/registration-categories/public',expectStatus:200,save:{category:'categories.0.id'}},
  {path:conf+'/registration-fees',as:'convenor',expectStatus:200,expectJson:{'fees.length':0}},
  {path:conf+'/registration-fees',as:'author',expectStatus:401},
  {method:'POST',path:'/api/auth/login',as:'author',body:{email:'contract-author-$RUN@example.com',password,role:'author',conference},expectStatus:200},
  {path:conf+'/registration-fees',as:'author',expectStatus:403},
  {method:'POST',path:conf+'/registration-categories/{{category}}/fees',as:'author',body:input,expectStatus:403},
  {method:'PATCH',path:conf+'/registration-fees/00000000-0000-4000-8000-000000000001',as:'author',body:input,expectStatus:403},
  {method:'DELETE',path:conf+'/registration-fees/00000000-0000-4000-8000-000000000001',as:'author',expectStatus:403},
  {method:'POST',path:conf+'/registration-categories/{{category}}/fees',as:'convenor',body:{...input,valid_until:from},expectStatus:400},
  {method:'POST',path:conf+'/registration-categories/{{category}}/fees',as:'convenor',body:{...input,fee_type:'invalid'},expectStatus:400},
  {method:'POST',path:conf+'/registration-categories/{{category}}/fees',as:'convenor',body:input,expectStatus:201,save:{fee:'id'}},
  {path:conf+'/registration-fees',as:'convenor',expectStatus:200,expectJson:{'fees.length':1,'fees.0.fee_type':'early_bird','fees.0.amount':'100.00','fees.0.currency':'NPR'}},
  {method:'POST',path:conf+'/registration-categories/{{category}}/fees',as:'convenor',body:{...input,valid_from:'2098-01-01T00:00:00.000Z',valid_until:'2100-01-01T00:00:00.000Z'},expectStatus:409},
  {method:'PATCH',path:conf+'/registration-fees/{{fee}}',as:'convenor',body:{...input,fee_type:'regular',amount:101.25},expectStatus:200,expectJson:{message:'Price updated.'}},
  {method:'PATCH',path:'/api/conferences/notif-$RUN-draft/registration-fees/{{fee}}',as:'convenor',body:{...input,fee_type:'regular',amount:101.25},expectStatus:403},
  {method:'PUT',path:conf+'/deadlines',as:'convenor',body:{deadlines:[{deadline_type:'registration',opens_at:new Date(Date.now()-3600000).toISOString(),closes_at:new Date(Date.now()+86400000).toISOString()}]},expectStatus:200},
  {method:'POST',path:conf+'/register',as:'author',body:{category_id:'{{category}}'},expectStatus:201,generatedRegistrationNumber:true,save:{registration:'id'},expectJson:{status:'pending',amount_due:101.25,currency:'NPR'}},
  {method:'DELETE',path:conf+'/registration-fees/{{fee}}',as:'convenor',expectStatus:200,expectJson:{message:'Price switched off (people already registered under it).',deactivated:true}},
  {method:'DELETE',path:conf+'/registration-fees/{{fee}}',as:'convenor',expectStatus:200,expectJson:{message:'Price switched off (people already registered under it).',deactivated:true}},
  {method:'POST',path:conf+'/registration-categories/{{category}}/fees',as:'convenor',body:{...input,fee_type:'late',amount:50,valid_from:'2100-01-01T00:00:00.000Z',valid_until:'2101-01-01T00:00:00.000Z'},expectStatus:201,save:{unusedFee:'id'}},
  {method:'DELETE',path:conf+'/registration-fees/{{unusedFee}}',as:'convenor',expectStatus:200,expectJson:{message:'Price deleted.',deactivated:false}},
  {method:'DELETE',path:conf+'/registration-fees/{{unusedFee}}',as:'convenor',expectStatus:404},
  {path:conf+'/registration-fees',as:'convenor',expectStatus:200,expectJson:{'fees.length':1,'fees.0.is_active':0,'fees.0.amount':'101.25'}},
]}]
