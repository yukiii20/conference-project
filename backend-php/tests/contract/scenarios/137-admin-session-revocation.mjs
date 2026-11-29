const password='Str0ng!Pass1'
export default [{name:'admin suspend revokes active sessions and reactivation restores access status',steps:[
 {method:'POST',path:'/api/auth/login',as:'target',body:{email:'admin-lifecycle-$RUN@example.com',password,role:'author',conference:'e2e-conf'},expectStatus:200},
 {method:'POST',path:'/api/auth/admin-login',as:'admin',body:{email:'e2e-admin@example.com',password},expectStatus:200},
 {path:'/api/admin/users?query=admin-lifecycle-$RUN%40example.com&page=1',as:'admin',expectStatus:200,expectJson:{'users.length':1,'users.0.status':'active'},save:{targetId:'users.0.id'}},
 {method:'POST',path:'/api/admin/users/{{targetId}}/suspend',as:'admin',expectStatus:200,expectJson:{message:'User suspended.'}},
 {path:'/api/auth/session',as:'target',expectStatus:200,expectJson:{user:null,roles:[],isAdmin:false,isSuperAdmin:false,conference:null}},
 {path:'/api/admin/users/{{targetId}}',as:'admin',expectStatus:200,expectJson:{status:'suspended'}},
 {method:'POST',path:'/api/admin/users/{{targetId}}/reactivate',as:'admin',expectStatus:200,expectJson:{message:'User reactivated.'}},
 {path:'/api/admin/users/{{targetId}}',as:'admin',expectStatus:200,expectJson:{status:'active'}},
 {method:'POST',path:'/api/auth/login',as:'target',body:{email:'admin-lifecycle-$RUN@example.com',password,role:'author',conference:'e2e-conf'},expectStatus:200},
]}]
