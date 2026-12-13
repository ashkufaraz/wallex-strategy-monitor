"""Check the trading setup flow using isolated HTTP responses and synthetic keys."""
import json
from pathlib import Path
from playwright.sync_api import sync_playwright

ROOT=Path(__file__).resolve().parent.parent
state=dict(allocation_pct=5,leverage=1,has_credentials=False,enabled=False,last_checked=0,scheduler_recent=False,connection_verified=False,verified_at=0,available_margin_usdt=None,can_enable=False,activation_blockers=['ابتدا کلیدها را ذخیره کنید.'],error=None,intents=[],sodium_available=True)
actions=[]
with sync_playwright() as pw:
    browser=pw.chromium.launch(headless=True,executable_path='C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe')
    page=browser.new_page(viewport=dict(width=1200,height=1000))
    errors=[]
    page.on('pageerror',lambda error:errors.append(str(error)))
    def route(r):
        path=r.request.url.split('http://panel.test/',1)[-1].split('?',1)[0]
        if path=='api.php':
            if r.request.method=='POST':
                body=r.request.post_data_json;actions.append(body['action'])
                if body['action']=='nobitex_trading_settings':
                    assert body['save_only'] and body['public_key']=='synthetic-public'
                    state.update(has_credentials=True,enabled=False)
                elif body['action']=='nobitex_trading_verify':
                    state.update(connection_verified=True,scheduler_recent=True,last_checked=1796450000,verified_at=1796450000,available_margin_usdt=1000,can_enable=True,activation_blockers=[])
                elif body['action']=='nobitex_trading_activate':
                    assert body['acknowledge_native_oco'];state['enabled']=True
                elif body['action']=='nobitex_trading_pause':state['enabled']=False
                elif body['action']=='nobitex_trade_history':
                    for item in state['intents']:
                        if item['id']==body['id']:
                            if body['operation']=='archive' and item['status'] not in ['CLOSED','CANCELLED','SKIPPED','REJECTED']:
                                item.update(status='ARCHIVE_CLOSING',archived=False)
                                item['plan']['archive_requested_at']=1
                                state.update(execution_blocked=True,execution_blocker='بستن معامله برای بایگانی در حال پیگیری است')
                            else:item['archived']=body['operation']=='archive'
                    if body['operation']=='delete':state['intents']=[t for t in state['intents'] if t['id']!=body['id']]
                else:raise AssertionError(body['action'])
                r.fulfill(json={'ok':True,'settings':dict(state)});return
            r.fulfill(json=dict(state));return
        if path.endswith('.js'):
            r.fulfill(body=(ROOT/'public'/path).read_text(encoding='utf-8'),content_type='application/javascript');return
        r.fulfill(body='''<html lang="fa" dir="rtl"><meta charset="utf-8"><body><section><div id="alerts"></div></section><script>async function request(body){const r=await fetch('api.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});return r.json();}</script><script src="nobitex-order-editor.js"></script><script src="nobitex-trading.js"></script></body></html>''',content_type='text/html')
    page.route('http://panel.test/**',route);page.goto('http://panel.test/')
    page.wait_for_selector('#nobitexTradingForm')
    activate=page.locator('[data-activate]');assert activate.is_disabled()
    assert page.get_by_text('قیمت سفارش · حد سود / حد ضرر',exact=True).count()==0
    page.locator('[name=public_key]').fill('synthetic-public');page.locator('[name=private_key]').fill('synthetic-secret')
    page.locator('#nobitexTradingForm button[type=submit]').click();page.wait_for_function("document.querySelector('[data-status]').textContent.includes('تنظیمات ذخیره شد')")
    assert page.locator('[name=private_key]').input_value()=='' and activate.is_disabled()
    page.locator('[data-verify]').click();page.wait_for_function("document.querySelector('[data-status]').textContent.includes('تأیید شد')")
    assert activate.is_disabled();page.locator('[data-consent]').check();assert activate.is_enabled()
    activate.click();page.wait_for_function("document.querySelector('[data-mode]').textContent.includes('روشن')")
    page.locator('[data-pause]').click();page.wait_for_function("document.querySelector('[data-mode]').textContent.includes('خاموش')")
    assert actions==['nobitex_trading_settings','nobitex_trading_verify','nobitex_trading_activate','nobitex_trading_pause']
    state['intents']=[dict(id=1,alert_id=1334,symbol='XAUTUSDT',status='SKIPPED',created=1,plan=dict(side='buy',entry=3741.3,take_profit=3749.7,execution_quote=3750.8,reason='Stop or target already crossed before entry')),dict(id=2,alert_id=1335,symbol='XAUTUSDT',status='CANCELLED',created=2,plan=dict(side='buy',entry=3741.3,entry_order_id=7441390633))]
    page.locator('[data-reload]').click();page.wait_for_selector('.nt-trade')
    assert page.locator('.nt-blocked').count()==2
    page.locator('.nt-trade').nth(1).locator('summary').click()
    assert '7441390633' in page.locator('[data-trades]').inner_text()
    assert '۱۲۰' in page.locator('[data-trades]').inner_text()
    assert 'عبور کرده' in page.locator('[data-trades]').inner_text()
    page.locator('[data-history-action=archive]').first.click()
    page.wait_for_function("document.querySelectorAll('.nt-trade').length===1")
    page.locator('[data-history-tab=archive]').click()
    assert page.locator('[data-history-action=restore]').count()==1
    page.locator('[data-history-action=restore]').click()
    page.wait_for_function("document.querySelectorAll('.nt-trade').length===0")
    page.locator('[data-history-tab=current]').click()
    assert page.locator('.nt-trade').count()==2
    page.once('dialog',lambda dialog:dialog.accept())
    page.locator('[data-history-action=delete]').first.click()
    page.wait_for_function("document.querySelectorAll('.nt-trade').length===1")
    assert not errors,errors
    state['intents']=[dict(id=7,alert_id=1361,symbol='BTCUSDT',status='SUBMITTING',created=1,plan=dict(side='sell',entry_order_id=10))]
    state.update(execution_blocked=True,execution_blocker='معاملهٔ حل‌نشده مانع ورود است')
    page.locator('[data-reload]').click()
    page.wait_for_function("document.querySelector('[data-mode]').textContent.includes('مسدود')")
    archive=page.locator('[data-history-action=archive]')
    assert archive.inner_text()=='بستن و بایگانی'
    archive.click()
    page.wait_for_function("document.querySelector('.nt-state').textContent.includes('بایگانی')")
    assert page.locator('[data-history-action=archive]').is_disabled()
    assert page.locator('.nt-trade').count()==1
    assert 'بستن موقعیت' in page.locator('[data-trades]').inner_text()
    assert 'پیگیری' in page.locator('[data-next]').inner_text()
    assert page.locator('[data-history-action=delete]').is_disabled()
    assert not errors,errors
    page.screenshot(path=str(ROOT/'data/nobitex-trading-panel.png'),full_page=True)
    page.set_viewport_size(dict(width=390,height=844))
    assert page.evaluate('document.documentElement.scrollWidth <= window.innerWidth')
    browser.close()
print('Trading UI save, verify, explicit native-OCO acceptance, activate/pause, editor removal and mobile layout passed.')
