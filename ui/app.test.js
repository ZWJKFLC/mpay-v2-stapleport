import test from 'node:test'
import assert from 'node:assert/strict'
import QRCode from 'qrcode'
import { ZeroAddress } from 'ethers'

test('stale tabs, clipboard and partial settlement require fresh host state',async()=>{
  const nodes={},events={},intervals={}
  const element=id=>nodes[id]??={hidden:true}
  const listen=(event,fn)=>events[event]=fn
  globalThis.document={getElementById:element,querySelectorAll:()=>[],documentElement:{},addEventListener:listen}
  globalThis.window={addEventListener:listen}
  globalThis.location={pathname:'/stapleport/checkout/'+'a'.repeat(48)+'/'}
  globalThis.localStorage={getItem:()=>null}
  let copied=false
  Object.defineProperty(globalThis,'navigator',{configurable:true,value:{clipboard:{writeText:async()=>{copied=true}}}})
  globalThis.setInterval=(fn,ms)=>intervals[ms]=fn
  QRCode.toDataURL=async()=>'data:image/png;base64,AAAA'
  const invoice={id:'demo',chainId:78756,token:ZeroAddress,symbol:'USDSP',address:'0x'+'1'.repeat(40),amount:'0.25',expiresAt:Date.now()+120000}
  const pending={state:'pending',invoice,rate:'USD'}
  let response=pending
  globalThis.fetch=async()=>({ok:!!response,json:async()=>response})
  await import('./app.js')
  await new Promise(resolve=>setImmediate(resolve))
  assert.equal(nodes.active.hidden,false)
  events.pagehide()
  assert.equal(nodes.active.hidden,true)
  response=null
  await events.pageshow()
  assert.equal(nodes.active.hidden,true)
  response=pending
  await intervals[5000]()
  assert.equal(nodes.active.hidden,false)
  response={state:'confirming',test:true}
  await nodes.copy.onclick()
  assert.equal(copied,false)
  assert.equal(nodes.active.hidden,true)
  assert.match(nodes.state.textContent,/请勿重复付款/)
  response={state:'review',test:true}
  await intervals[5000]()
  assert.equal(nodes.done.hidden,false)
  assert.equal(nodes.active.hidden,true)
})
