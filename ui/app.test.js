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

const account='0x'+'1'.repeat(40)
const hash='0x'+'b'.repeat(64)
const key='collect:sent:demo'
async function checkout(mode,cache=new Map()){
  const elements={},events={},intervals={},listeners={}
  const invoice={id:'demo',chainId:78756,token:ZeroAddress,symbol:'USDSP',amount:'1.00',
    address:'0x'+'2'.repeat(40),expiresAt:Date.now()+120000}
  let chains=0,accounts=0,ready
  const tab={elements,events,cache,sent:0,checks:0,poll:()=>intervals[5000]()}
  const loaded=new Promise(resolve=>{ready=resolve})
  const listen=(name,fn)=>{events[name]=fn}
  globalThis.document={getElementById:id=>elements[id]??={hidden:true},documentElement:{},querySelectorAll:()=>[],addEventListener:listen}
  globalThis.location={pathname:'/stapleport/checkout/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/'}
  globalThis.window={addEventListener:listen,ethereum:{
    on:(name,fn)=>{listeners[name]=fn},removeListener:name=>{delete listeners[name]},
    request:async({method})=>{
      if(method==='eth_requestAccounts') return [account]
      if(method==='eth_accounts') return [++accounts===2 && mode==='account'?invoice.address:account]
      if(method==='eth_chainId') return ++chains===2 && mode==='chain'?'0x38':'0x133a4'
      assert.equal(method,'eth_sendTransaction')
      assert.match(cache.get(key),/^waiting:/)
      tab.sent++
      if(mode==='refused') throw {code:4001}
      if(mode==='refused-hash') throw {code:4001,data:{transactionHash:hash}}
      if(mode==='unknown') throw Error('wallet disconnected')
      if(mode==='other-tab') {
        cache.set(key,hash)
        throw {code:4001}
      }
      return hash
    }
  }}
  const locks={request:async(name,opts,fn)=>{
    assert.equal(name,key)
    assert.equal(opts.ifAvailable,true)
    if(mode==='competing') cache.set(key,'waiting:other')
    if(mode==='event') listeners.accountsChanged([invoice.address])
    if(mode==='hidden') events.pagehide()
    return fn(mode==='busy'?null:{})
  }}
  Object.defineProperty(globalThis,'navigator',{value:{locks},configurable:true})
  globalThis.localStorage={
    getItem:k=>cache.get(k)??null,
    setItem:(k,v)=>{if(mode==='storage') throw Error();cache.set(k,v)},
    removeItem:k=>cache.delete(k)
  }
  globalThis.setInterval=(fn,ms)=>{intervals[ms]=fn;if(ms===5000) ready()}
  globalThis.fetch=async()=>{
    tab.checks++
    const state=mode==='already-paid' && tab.checks>=2?'test_paid':'pending'
    return {ok:true,json:async()=>({invoice:{...invoice,address:state==='pending'?invoice.address:null},rate:'',state,test:true})}
  }
  await import('./app.js?'+mode+Math.random())
  await loaded
  await elements.connect.onclick()
  tab.pay=()=>elements.send.onclick()
  return tab
}

for(const mode of ['chain','account','event','storage','busy','hidden']) {
  test('no waiting marker when the request was not sent: '+mode, async()=>{
    const tab=await checkout(mode)
    await tab.pay()
    assert.equal(tab.sent,0)
    assert.equal(tab.cache.size,0)
    if(mode==='hidden')await tab.poll()
    assert.equal(tab.elements.active.hidden,false)
    await tab.pay()
    if(mode==='chain'||mode==='account') assert.equal(tab.sent,1)
  })
}
test('rejection requires a fresh status check before retry',async()=>{
  const tab=await checkout('refused')
  await tab.pay()
  assert.equal(tab.sent,1)
  assert.equal(tab.cache.size,0)
  assert.equal(tab.checks,3)
  assert.equal(tab.elements.active.hidden,false)
})
for(const mode of ['unknown','refused-hash','other-tab','success']) {
  test('keep broadcast protection across double click and reload: '+mode,async()=>{
    const tab=await checkout(mode)
    await Promise.all([tab.pay(),tab.pay()])
    assert.equal(tab.sent,1)
    if(mode==='success'||mode==='other-tab')assert.equal(tab.cache.get(key),hash)
    else assert.match(tab.cache.get(key),/^waiting:/)
    await tab.poll()
    assert.equal(tab.elements.active.hidden,true)
    const reloaded=await checkout('reload',tab.cache)
    assert.equal(reloaded.elements.active.hidden,true)
    await reloaded.pay()
    assert.equal(reloaded.sent,0)
    if(mode==='success')assert.ok(reloaded.elements.receipt.href.endsWith(hash))
  })
}
test('a competing tab wins during final verification',async()=>{
  const tab=await checkout('competing')
  await tab.pay()
  assert.equal(tab.sent,0)
  assert.equal(tab.cache.get(key),'waiting:other')
  assert.equal(tab.elements.active.hidden,true)
})
test('storage events pause the old tab and require a fresh check on release',async()=>{
  const tab=await checkout('watch')
  tab.cache.set(key,'waiting')
  tab.events.storage({key,newValue:'waiting'})
  assert.equal(tab.elements.active.hidden,true)
  await tab.pay()
  assert.equal(tab.sent,0)
  tab.cache.delete(key)
  tab.events.storage({key,newValue:null})
  assert.equal(tab.elements.active.hidden,true)
  await new Promise(resolve=>setImmediate(resolve))
  assert.equal(tab.checks,2)
  assert.equal(tab.elements.active.hidden,false)
})
test('an order settled in another tab blocks signing',async()=>{
  const tab=await checkout('already-paid')
  await tab.pay()
  assert.equal(tab.sent,0)
  assert.equal(tab.cache.size,0)
  assert.equal(tab.elements.active.hidden,true)
  assert.equal(tab.elements.done.hidden,false)
})
