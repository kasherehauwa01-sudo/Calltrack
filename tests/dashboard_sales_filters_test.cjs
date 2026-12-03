const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
const html=fs.readFileSync(path.join(__dirname,'../analizmop/index.html'),'utf8');
const source=html.slice(html.indexOf('let dashboardSalesChart='),html.indexOf('function renderCallTypeTags('));
const nodes=new Map();
const node=id=>{if(!nodes.has(id))nodes.set(id,{value:id==='dashboardSalesMetric'?'revenue':'',hidden:false,addEventListener(){}});return nodes.get(id);};
const requests=[];
function fixture(input){
  const {year,date_from,date_to}=input;
  const first=date_from?Number(date_from.slice(0,4))*12+Number(date_from.slice(5,7))-1:year*12;
  const last=date_to?Number(date_to.slice(0,4))*12+Number(date_to.slice(5,7))-1:first+11;
  const rows=offset=>Array.from({length:last-first+1},(_,i)=>({year:Math.floor((first+i)/12)-offset,month:(first+i)%12+1,revenue:input.managers.length*100,checks:input.managers.length,units:2}));
  return {status:'success',year,previous_year:year-1,as_of:'2026-12-02',items:rows(0),previous_items:rows(1),...(date_from?{date_from,date_to}:{})};
}
const context=vm.createContext({console,Intl,Date,JSON,Number,Array,String,Set,document:{getElementById:node},
  window:{calltrackApi:{withCsrf:headers=>({...headers,'X-CSRF-Token':'fixture-session-token'})}},
  Chart:class{constructor(el,config){this.data=config.data;this.options=config.options;}destroy(){}},
  fetch:async(url,options)=>{const input=JSON.parse(options.body);requests.push({url,options,input});return {ok:true,status:200,json:async()=>fixture(input)};}});
vm.runInContext(`let activePeriod='all';const activeManagers=new Set(['A','B']);const els={dateFrom:{value:''},dateTo:{value:''}};
  const formatDateLocal=d=>d.toISOString().slice(0,10);
  const getPeriodRange=p=>({from:new Date('2026-12-01'),to:new Date('2026-12-02')});`,context);
vm.runInContext(source,context);
const run=s=>vm.runInContext(s,context);
(async()=>{
  await run("dashboardSalesYear.value='2026';refreshDashboardSales()");
  assert.equal(requests.length,1);assert.equal(run('dashboardSalesChart.data.datasets[0].data[0]'),200);
  assert.equal(requests[0].options.method,'POST');
  assert.equal(requests[0].options.headers['X-CSRF-Token'],'fixture-session-token');
  assert.equal(requests[0].options.headers['Content-Type'],'application/json');
  await run("activePeriod='month';refreshDashboardSales()");
  assert.equal(requests[1].input.date_from,'2026-12-01');assert.equal(requests[1].input.date_to,'2026-12-02');
  assert.equal(run('dashboardSalesChart.data.labels.length'),1);assert.equal(node('dashboardSalesYear').disabled,true);
  await run("activeManagers.delete('B');refreshDashboardSales()");
  assert.equal(run('dashboardSalesChart.data.datasets[0].data[0]'),100);
  assert.deepEqual(requests[2].input.managers,['A']);assert.equal(requests[2].options.method,'POST');
  await run("dashboardSalesMetric.value='checks';refreshDashboardSales(true)");
  assert.equal(requests.length,3);assert.equal(run('dashboardSalesChart.data.datasets[0].data[0]'),1);
  await run("activePeriod='custom';els.dateFrom.value='2025-12-28';els.dateTo.value='2026-01-03';refreshDashboardSales()");
  assert.equal(run('dashboardSalesChart.data.labels.length'),2);
  assert.equal(run('dashboardSalesChart.data.labels[0]'),'Декабрь 2025');
  await run("activeManagers.clear();refreshDashboardSales()");
  assert.equal(run('dashboardSalesChart.data.datasets[0].data[0]'),0);assert.equal(node('dashboardSalesPlot').hidden,false);
  await run("els.dateTo.value='2025-01-01';refreshDashboardSales()");
  assert.match(node('dashboardSalesStatus').textContent,/корректные/);assert.equal(node('dashboardSalesPlot').hidden,true);
  context.fetch=async()=>({ok:false,status:502,json:async()=>{throw new SyntaxError("Unexpected token '<'");}});
  await run("activePeriod='all';refreshDashboardSales()");
  assert.match(node('dashboardSalesStatus').textContent,/HTTP 502/);assert.equal(node('dashboardSalesRetry').hidden,false);
  // An old request arriving last must not erase the latest selection.
  const pending=[];context.fetch=async(url,options)=>new Promise(resolve=>pending.push({resolve,input:JSON.parse(options.body)}));
  const old=run("activeManagers.add('A');refreshDashboardSales()");
  const latest=run("activeManagers.add('B');refreshDashboardSales()");
  pending[1].resolve({ok:true,json:async()=>fixture(pending[1].input)});await latest;
  pending[0].resolve({ok:true,json:async()=>fixture(pending[0].input)});await old;
  assert.equal(run('dashboardSalesChart.data.datasets[0].data[0]'),2);
  console.log('PASS: periods, partial/cross-year ranges, manager subset/empty, metrics, HTML error, stale responses');
})().catch(error=>{console.error(error);process.exitCode=1;});
