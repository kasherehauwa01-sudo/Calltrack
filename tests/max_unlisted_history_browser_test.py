"""Chromium renders actual history functions with responses from isolated authenticated API."""
import re
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
from max_unlisted_history_http_test import rows,foreign,next_day
root=Path(__file__).resolve().parents[1]
html=(root/'analizmop/index.html').read_text()
def function(name):
    start=html.index('function '+name+'(')
    end=html.find('\nfunction ',start+1)
    return html[start:end if end>=0 else None]
styles='\n'.join(re.findall(r'<style[^>]*>(.*?)</style>',html,re.S))
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
    for zone in ['UTC','America/Los_Angeles']:
        page=browser.new_page(timezone_id=zone)
        page.set_content('<style>'+styles+'</style><div id="view" class="active"></div><span id="clientSummaryCount"></span><span id="clientSummarySales"></span><span id="clientSummaryAmount"></span><div id="clientCallsList"></div>')
        page.add_script_tag(content="""
        const els={clientCallsList:document.querySelector('#clientCallsList'),clientCallsView:document.querySelector('#view')};
        let allCalls=[],testGroups=[],testRows=[],renderedSaleGroups=new Map(),activeClientManager='Василий Коляев';
        const clientRecordsByPhone=new Map(),clientRecordsByEmail=new Map();
        const groupCallsByClient=()=>testGroups;
        const getClientPeriodRange=()=>({from:new Date(2026,11,3),to:new Date(2026,11,3)});
        const formatDateLocal=()=> '2026-12-03';
        const createLocalDate=(...parts)=>new Date(...parts);
        const normalizeClientLookupPhone=v=>String(v||'').replace(/\\D/g,'').slice(-10);
        const normalizeClientLookupEmail=v=>String(v||'').toLowerCase();
        const clientManagerNameKey=v=>String(v||'').toLowerCase();
        const maxReferenceForGroup=g=>({call_id:g.calls[0]?.sqlId||'',email_id:g.emails?.[0]?.id||''});
        const loadMaxHistory=(identity)=>({status:'ready',items:identity.startsWith('[')?testRows:[]});
        const summarizeClientHistory=groups=>({clientCount:groups.length,saleCount:0,totalAmount:0});
        const clientSalesAvailable=()=>true,formatRubles=v=>String(v)+' руб.';
        const escapeHtml=v=>String(v).replace(/[<>&"]/g,c=>({'<':'&lt;','>':'&gt;','&':'&amp;','"':'&quot;'}[c]));
        const formatDateDisplay=v=>v.split('-').reverse().join('.');
        const callHasHistoryDetails=()=>false,formatCallDuration=()=> '00:20',formatCallDurationDot=()=> '00:20';
        const parseDurationSeconds=()=>20,groupSalesByDate=()=>[],sortClientTimelineEvents=e=>e;
        const renderClientEmailCard=()=>'<article data-email-id="1">Email</article>';
        """)
        page.add_script_tag(content='\n'.join(function(n) for n in ['maxBusinessTime','maxEventTime','renderMaxHistoryCard','maxDirectoryIdsForGroup','maxIdentityForGroup','maxStandaloneTimelineGroup','renderClientRow','renderClientCalls']))
        page.evaluate('(rows)=>{testRows=rows;renderClientCalls();}',rows)
        listing=page.locator('#clientCallsList')
        example=listing.locator('.client-row').filter(has=page.get_by_text('9093938495',exact=True))
        expect(example).to_have_count(1)
        expect(example.locator('.max-message')).to_have_count(1)
        expect(example).to_contain_text('Входящие: 2');expect(example).to_contain_text('Исходящие: 2')
        expect(example).to_contain_text('03.12.2026')
        page.evaluate('renderClientCalls()')
        expect(example.locator('.max-message')).to_have_count(1)
        # Exact unlisted call joins once; known call+email joins one directory MAX aggregate.
        page.evaluate("""()=>{
          const call=phone=>({phone,userPhone:'web-user-1',manager:'Василий Коляев',sqlId:100,__dt:new Date(2026,11,3,12),__type:'Исходящий',duration:20});
          clientRecordsByPhone.set('9992223344',[{id:'client-1'}]);
          clientRecordsByEmail.set('buyer@example.test',[{id:'client-1'}]);
          testGroups=[
            {displayName:'9093938495',client:'9093938495',calls:[call('+79093938495')],emails:[]},
            {displayName:'Покупатель',client:'Покупатель',calls:[call('9992223344')],emails:[{id:1,client_email:'buyer@example.test',__dt:new Date(2026,11,3,12)}]}
          ];renderClientCalls();
        }""")
        expect(example).to_have_count(1);expect(example.locator('.max-message')).to_have_count(1)
        known=listing.locator('.client-row').filter(has=page.get_by_role('button',name='Покупатель',exact=True))
        expect(known.locator('.max-message')).to_have_count(1);expect(known.locator('[data-email-id]')).to_have_count(1)
        expect(listing.locator('.max-message')).to_have_count(4)
        # Ambiguity is never attributed to either directory client.
        page.evaluate("""()=>{
          clientRecordsByPhone.set('9093938497',[{id:'amb-a'},{id:'amb-b'}]);
          testGroups.push({displayName:'Ambiguous call',client:'Ambiguous call',calls:[{phone:'9093938497',sqlId:101,userPhone:'web-user-1',__dt:new Date(2026,11,3),__type:'Исходящий'}],emails:[]});
          renderClientCalls();
        }""")
        expect(listing.locator('.client-row').filter(has_text='Ambiguous call').locator('.max-message')).to_have_count(0)
        expect(listing.locator('.client-row').filter(has=page.get_by_text('9093938497',exact=True)).locator('.max-message')).to_have_count(1)
        # Do not attach a fallback to a multi-phone or different-account row.
        page.evaluate("""()=>{
          const c=(phone,owner)=>({phone,userPhone:owner,__dt:new Date(2026,11,3),__type:'Исходящий'});
          testGroups=[
            {displayName:'Mixed numbers',client:'Mixed numbers',calls:[c('9093938495','web-user-1'),c('9093938496','web-user-1')],emails:[]},
            {displayName:'Other owner',client:'Other owner',calls:[c('9093938495','web-user-2')],emails:[]}
          ];renderClientCalls();
        }""")
        expect(listing.locator('.client-row').filter(has_text='Mixed numbers').locator('.max-message')).to_have_count(0)
        expect(listing.locator('.client-row').filter(has_text='Other owner').locator('.max-message')).to_have_count(0)
        expect(example.locator('.max-message')).to_have_count(1)
        # Switch to an actual separately authenticated manager response.
        page.evaluate('(data)=>{testGroups=[];testRows=data;activeClientManager="Two";renderClientCalls();}',foreign)
        expect(example).to_contain_text('Входящие: 1');expect(example).to_contain_text('Исходящие: 0')
        page.evaluate('(data)=>{testRows=data;renderClientCalls();}',next_day)
        expect(listing.locator('.max-message')).to_have_count(1)
        expect(listing).to_contain_text('04.12.2026')
        page.evaluate('testRows=[];renderClientCalls()')
        expect(listing.locator('.max-message')).to_have_count(0)
        page.close()
    browser.close()
print('MAX unlisted browser: 2/2 card, exact-phone merge, known call/email dedup, ambiguity, manager/date responses, two timezones OK')
