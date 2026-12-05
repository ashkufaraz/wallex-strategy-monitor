const fs=require('fs'),vm=require('vm'),assert=require('assert');
const elements={};const element=id=>elements[id]||(elements[id]={value:'',innerHTML:''});
const escape=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const context={document:{getElementById:element},esc:escape,time:n=>n?'time:'+n:'unknown',exchangeUI:{filter:'all',matches(r){return this.filter==='all'||r.exchange===this.filter;},label:x=>x}};
vm.runInNewContext(fs.readFileSync('public/outcomes.js','utf8').replace('outcomeUI.init();','')+';globalThis.ui=outcomeUI;',context);
const ui=context.ui;
const row=(id,cohort,result,status='STOPPED')=>({alert_id:id,strategy_id:'plan_'+id,exchange:'binance',cohort,started:100,last_check:200,snapshot:{name:'<img src=x onerror=alert(1)>',entry_price:100},state:{status,tp1_result:result,targets:[{price:110,hit_at:result==='WIN'?150:null}]}});
const rows=[row(1,'preliminary','WIN'),row(2,'confirmed','LOSS'),row(3,'confirmed',null,'AMBIGUOUS'),row(4,'confirmed',null,'OPEN')];
const g=ui.summarize(rows);assert.strictEqual(g.all.win_rate,50);assert.strictEqual(g.preliminary.win_rate,100);assert.strictEqual(g.confirmed.win_rate,0);assert.strictEqual(g.confirmed.ambiguous,1);assert.strictEqual(g.all.pending,2);
ui.render(rows);assert(!element('outcomeRows').innerHTML.includes('<img'));assert(element('outcomeRows').innerHTML.includes('&lt;img'));assert(element('outcomeSummary').innerHTML.includes('Win Rate'));
element('outcomeCohort').value='preliminary';assert.strictEqual(ui.filtered().length,1);
element('outcomeCohort').value='';context.exchangeUI.filter='wallex';assert.strictEqual(ui.filtered().length,0);
const html=fs.readFileSync('public/index.html','utf8');assert(html.includes('time(a.payload.strategy_created_at)'));assert(html.includes('زمان صدور هشدار: ${time(a.created)}'));assert(!html.includes('زمان ثبت: ${time(a.created)}'));
const exchanges=fs.readFileSync('public/exchange.js','utf8');assert.strictEqual((exchanges.match(/option value="binance"/g)||[]).length,3);
console.log('Outcome cohort rates, ambiguity exclusion, filters, escaping, creation-time rendering, and Binance selectors passed.');

const duplicate={...rows[0],alert_id:10,cohort:'confirmed'};const later={...duplicate,alert_id:11,state:rows[1].state};const once=ui.summarize([rows[0],duplicate,later]);assert.strictEqual(once.all.wins,1);assert.strictEqual(once.all.losses,0);assert.strictEqual(once.all.alerts,1);assert(element('outcomeRows').innerHTML.includes('data-outcome-strategy'));

assert(/<summary>[^]*?data-outcome-strategy=[^]*?<\/summary>/.test(element('outcomeRows').innerHTML));assert(element('outcomeRows').innerHTML.includes('\u062c\u0632\u0626\u06cc\u0627\u062a \u0627\u0633\u062a\u0631\u0627\u062a\u0698\u06cc'));

context.exchangeUI.filter='all';ui.render([{...rows[0],can_manage:true}]);assert(element('outcomeRows').innerHTML.includes('data-delete-outcome="1"'));ui.render([{...rows[0],can_manage:false}]);assert(!element('outcomeRows').innerHTML.includes('data-delete-outcome'));

// Display order follows the timestamp shown as the latest outcome check.
context.exchangeUI.filter='all';
const older=row(21,'confirmed','WIN'),newer=row(22,'confirmed','LOSS'),pending=row(23,'confirmed',null,'OPEN');
older.last_check=1000;older.state.targets[0].hit_at=900;
newer.last_check=3000;newer.state.closed_at=100;
pending.last_check=2000;
ui.render([older,pending,newer]);
const ordered=element('outcomeRows').innerHTML;
assert(ordered.indexOf('data-outcome="22"')<ordered.indexOf('data-outcome="23"'));
assert(ordered.indexOf('data-outcome="23"')<ordered.indexOf('data-outcome="21"'));
console.log('Latest outcome check sorts descending regardless of target hit time or result.');
const rejected={...row(1320,'confirmed','WIN','EXCLUDED_ENTRY_GAP'),strategy_id:'same-plan',state:{status:'EXCLUDED_ENTRY_GAP',tp1_result:'WIN',targets:[{price:43150,hit_at:150}],entry_guard:{gap_pct:0.8430370762,max_gap_pct:0.5,entry_price:45180,observed_price:44802.3}}};
const valid={...row(1321,'confirmed','WIN'),strategy_id:'same-plan',started:101};
const eligible=ui.summarize([rejected,valid]);assert.strictEqual(eligible.all.wins,1);assert.strictEqual(eligible.all.alerts,1);assert.strictEqual(eligible.all.excluded,1);assert.strictEqual(eligible.all.pending,0);
ui.render([rejected,valid]);assert(ui.alert(1320).includes('0.843'));assert(!ui.alert(1320).includes('رسیده'));assert.strictEqual(ui.tone(rejected),'outcome-pending');assert.strictEqual(ui.resultMatches(rejected,'WIN'),false);assert.strictEqual(ui.resultMatches(rejected,'PENDING'),false);assert.strictEqual(ui.resultMatches(rejected,'EXCLUDED'),true);
assert(!element('outcomeTargets').innerHTML.includes('حد سود 2'));
console.log('Excluded alerts remain visible but cannot affect wins, pending totals, target counts, filters, or the valid same-strategy baseline.');
