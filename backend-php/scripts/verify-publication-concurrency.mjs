const password='Str0ng!Pass1'
const endpoints={node:process.env.NODE_BASE??'http://127.0.0.1:4100',php:process.env.PHP_BASE??'http://127.0.0.1:4227'}
const marker=process.argv[2]
if(!marker||!/^[a-z0-9_-]{6,35}$/i.test(marker))throw new Error('Provide the exact synthetic fixture marker.')

async function request(base,path,options={}){
  const response=await fetch(base+path,options);const text=await response.text();let body;try{body=JSON.parse(text)}catch{body=text}
  return{status:response.status,body,response}
}
async function concurrentBatch(name,base,prefix){
  const slug=`pub-${prefix}${marker}`
  const login=await request(base,'/api/auth/admin-login',{method:'POST',headers:{'content-type':'application/json'},body:JSON.stringify({email:'e2e-admin@example.com',password})})
  if(login.status!==200)throw new Error(`${name} synthetic admin login failed with ${login.status}.`)
  const cookie=login.response.headers.getSetCookie().map(x=>x.split(';')[0]).join('; ')
  const conference=await request(base,`/api/conferences/${slug}`)
  if(conference.status!==200)throw new Error(`${name} publication conference lookup failed with ${conference.status}.`)
  const url=`/api/conferences/${conference.body.conference.id}/paper-publications/publish-all`
  const results=await Promise.all([0,1].map(()=>request(base,url,{method:'POST',headers:{cookie,'content-type':'application/json'},body:'{}'})))
  const normalized=results.map(({status,body})=>({status,published:body?.published,message:body?.message})).sort((a,b)=>(a.published??-1)-(b.published??-1))
  if(normalized.some(x=>x.status!==200)||JSON.stringify(normalized.map(x=>x.published))!==JSON.stringify([0,2]))throw new Error(`${name} concurrent publication results differ: ${JSON.stringify(normalized)}.`)
  return normalized
}

const [node,php]=await Promise.all([concurrentBatch('Node',endpoints.node,'zn'),concurrentBatch('PHP',endpoints.php,'zp')])
if(JSON.stringify(node)!==JSON.stringify(php))throw new Error(`Node/PHP concurrent outcomes differ: ${JSON.stringify(node)} vs ${JSON.stringify(php)}.`)
console.log('Concurrent publish-all matched on Node and PHP: one request published two eligible papers; the other published zero.')
