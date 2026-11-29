const password='Str0ng!Pass1'
export default [{name:'platform admin user list and detail reads',steps:[
  {method:'POST',path:'/api/auth/login',as:'convenor',body:{email:'e2e-convenor@example.com',password,role:'convenor',conference:'e2e-conf'},expectStatus:200,save:{userId:'user.id'}},
  {path:'/api/admin/users',as:'anonymous',expectStatus:401},
  {path:'/api/admin/users',as:'convenor',expectStatus:403},
  {method:'POST',path:'/api/auth/admin-login',as:'admin',body:{email:'e2e-admin@example.com',password},expectStatus:200},
  {path:'/api/admin/users?status=invalid',as:'admin',expectStatus:400},
  {path:'/api/admin/users?page=0',as:'admin',expectStatus:400},
  {path:'/api/admin/users?query=e2e-convenor%40example.com&status=active&page=1',as:'admin',expectStatus:200,expectJson:{'users.length':1,'users.0.email':'e2e-convenor@example.com','users.0.status':'active',page:1,page_size:50,total:1}},
  {path:'/api/admin/users/{{userId}}',as:'admin',expectStatus:200,expectJson:{email:'e2e-convenor@example.com',status:'active','memberships.0.conference_slug':'e2e-conf','memberships.0.role_code':'convenor'}},
  {path:'/api/admin/users/00000000-0000-4000-8000-000000000000',as:'admin',expectStatus:404},
]}]
