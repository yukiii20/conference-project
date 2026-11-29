const password='Str0ng!Pass1', conference='notif-$RUN-open', conf='/api/conferences/{{conf}}'
const message={subject:'Thank you for joining {{conference_name}}',body_html:'<p>Thank you {{first_name}}.</p>',recipient_groups:['attendees_registered']}
export default [{name:'ended conference post-conference email send and history',steps:[
  {path:'/api/conferences/notif-$RUN-open',expectStatus:200,save:{conf:'conference.id'}},
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference},expectStatus:200},
  {path:conf+'/post-conference-email',as:'convenor',expectStatus:200,expectJson:{ended:true,'sent.length':0,reminder:true}},
  {method:'POST',path:conf+'/post-conference-email/send',as:'convenor',body:message,expectStatus:201,expectJson:{recipient_count:2,previously_sent:0}},
  {method:'POST',path:conf+'/post-conference-email/send',as:'convenor',body:{...message,recipient_groups:['attendees_registered']},expectStatus:201,expectJson:{recipient_count:2,previously_sent:1}},
  {path:conf+'/post-conference-email',as:'convenor',expectStatus:200,expectJson:{ended:true,'sent.length':2,reminder:false,'sent.0.status':'sent','sent.0.recipient_count':2}},
  {method:'POST',path:conf+'/post-conference-email/send',as:'convenor',body:{...message,recipient_groups:['reviewers']},expectStatus:400,expectJson:{'error.message':'No one matches the chosen recipient groups.'}},
  {path:conf+'/post-conference-email',as:'convenor',expectStatus:200,expectJson:{ended:true,'sent.length':2,reminder:false}},
]}]
