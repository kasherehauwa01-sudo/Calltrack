const {chromium}=require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const assert=require('node:assert/strict');
const path=require('node:path');
const root=path.resolve(__dirname,'..');
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH || '/usr/bin/chromium',headless:true});
 try{
  for(const role of ['admin','supervisor','manager']){
   const page=await browser.newPage({viewport:{width:role==='manager'?390:1280,height:900}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
   await page.setContent('<button id="openTasks">Задачи</button><span id="tasksCount"></span><div id="tasksView"></div>');
   await page.addStyleTag({content:'body{font-family:Arial;background:#f5f7fa;padding:16px;margin:0}button,input,textarea,select{font:inherit}.clients-filters,.updates-actions{display:flex;gap:12px;flex-wrap:wrap;margin:12px 0}.clients-filters label{display:grid;gap:6px}'});
   await page.addStyleTag({path:path.join(root,'analizmop/manager-tasks.css')});
   await page.evaluate(role=>{
    window.role=role;window.calls=[];window.hold=false;
    const managers=[{id:3,display_name:'Иванов',is_active:1},{id:4,display_name:'Петров',is_active:1},{id:6,display_name:'Сидоров',is_active:1},{id:5,display_name:'Неактивный',is_active:0}];
    window.rows=[{id:'one',family:'MANUAL',client_id:null,title:'Исходная задача',description:'Исходная задача',assignee_id:3,assignee_name:'Иванов',status:'OPEN',priority:'NORMAL',due_at:'2026-01-01 20:59:59',due_date:'2026-01-01',due_label:'Просрочено',created_at:'2026-01-01 10:00:00',created_by:1,creator_name:'Администратор',version:1,result:''}];
    window.calltrackApi={requestJson:async(url,options)=>{
     const body=options.body?JSON.parse(options.body):null;window.calls.push({url,method:options.method,body});
     if(window.hold&&options.method==='POST')await new Promise(resolve=>window.releaseSave=resolve);
     if(options.method==='POST'){
      const ids=body.assignee_ids.map((id,i)=>{
       const key='created-'+id;window.rows.push({...window.rows[0],id:key,assignee_id:id,assignee_name:managers.find(m=>m.id===id).display_name,title:body.description,description:body.description,due_date:body.due_date,due_label:'Сегодня',version:1});return key;
      });return {ids,batch_id:'test-batch'};
     }
     if(options.method==='PATCH'){
      const task=window.rows.find(t=>t.id===body.id);Object.assign(task,body,{version:task.version+1});if(body.description)task.title=body.description;
      if(['DONE','CANCELLED'].includes(task.status))task.due_label='';return {status:'success'};
     }
     if(options.method==='DELETE'){window.rows=window.rows.filter(t=>t.id!==body.id);return {status:'success'};}
     if(url.includes('count_only'))return {unfinished_count:window.rows.filter(t=>['OPEN','IN_PROGRESS'].includes(t.status)).length};
     const q=new URL(url,'http://fixture').searchParams;
     if(q.has('id'))return {role,task:window.rows.find(t=>t.id===q.get('id')),client:null,history:[{event_type:'CREATED',actor_name:'Администратор',created_at:'2026-01-01',data_json:'{}'}]};
     return {role,items:window.rows.filter(t=>role!=='manager'||t.assignee_id===3),assignees:role==='manager'?[]:managers,types:[],next_after:null,unfinished_count:window.rows.length};
    }};
   },role);
   await page.addScriptTag({path:path.join(root,'analizmop/manager-tasks.js')});
   await page.evaluate(role=>document.querySelector('#openTasks').onclick=()=>window.openManagerTasks({id:role==='manager'?3:1,role}),role);
   await page.getByRole('button',{name:'Задачи',exact:true}).click();await page.locator('[data-task="one"]').waitFor();
   assert.match(await page.locator('[data-task="one"]').innerText(),/Поставил: Администратор/);
   assert.match(await page.locator('[data-task="one"]').innerText(),/Просрочено/);
   assert.equal(await page.locator('#taskCreate').count(),role==='manager'?0:1);
   assert.equal(await page.locator('#taskManagerFilter').count(),role==='manager'?0:1);
   await page.locator('#taskDueFilter').selectOption('today');await page.waitForFunction(()=>window.calls.at(-1).url.includes('due=today'));
   await page.locator('[data-task="one"]').click();await page.locator('#taskEdit').waitFor();
   assert.equal(await page.locator('#taskClientCard').count(),0,'clientless manual task has no client API');
   assert.equal(await page.locator('#taskEditManual').count(),role==='manager'?0:1);
   assert.equal(await page.locator('#taskDelete').count(),role==='manager'?0:1);
   assert.equal(await page.locator('#taskResult').isDisabled(),role==='supervisor');
   assert.equal(await page.locator('#taskEdit [name=status]').isDisabled(),role==='supervisor');
   assert.equal(await page.locator('#taskResult').getAttribute('required'),null);
   assert.equal(await page.locator('[name=assignee_id]').count(),0,'existing assignee is immutable');
   if(role==='manager'){
    assert.equal(await page.locator('[name=due_date]').count(),0);
    for(const status of ['DONE','IN_PROGRESS']){
     await page.locator('[name=status]').selectOption(status);await page.locator('#taskResult').fill('');await page.locator('#taskEdit [type=submit]').click();await page.locator('[data-task="one"]').waitFor();
     if(status==='DONE')assert.equal(await page.locator('[data-task="one"] .task-deadline').count(),0);
     await page.locator('[data-task="one"]').click();await page.locator('#taskEdit').waitFor();
    }
   }else{
    await page.locator('#taskEditManual').click();await page.getByRole('dialog').waitFor();
    assert.equal(await page.locator('#taskComposer [name=assignee_ids]').count(),0);
    await page.locator('#taskComposer [name=description]').fill('Обновлённый текст <script>');
    await page.locator('#taskComposer [name=due_date]').fill('2026-12-10');
    await page.locator('#taskComposer [type=submit]').click();await page.locator('#taskDescription').filter({hasText:'Обновлённый текст <script>'}).waitFor();
    const edit=await page.evaluate(()=>window.calls.find(c=>c.method==='PATCH').body);
    assert.equal(edit.due_date,'2026-12-10');assert.equal(Object.hasOwn(edit,'assignee_id'),false);assert.equal(Object.hasOwn(edit,'status'),false);
    page.once('dialog',d=>d.dismiss());await page.locator('#taskDelete').click();assert.equal(await page.evaluate(()=>window.calls.filter(c=>c.method==='DELETE').length),0);
    page.once('dialog',d=>{assert.equal(d.message(),'Удалить задачу?');d.accept();});await page.locator('#taskDelete').click();await page.locator('#taskCreate').waitFor();
    assert.equal(await page.locator('[data-task="one"]').count(),0);
    await page.locator('#taskCreate').click();await page.getByRole('dialog').waitFor();
    assert.equal(await page.locator('[name=assignee_ids]').count(),3);assert.equal(await page.locator('[name=due_date]').getAttribute('type'),'date');
    await page.locator('#newTaskBack').click();await page.locator('#taskComposer').waitFor({state:'detached'});assert.equal(await page.evaluate(()=>window.calls.filter(c=>c.method==='POST').length),0);
    // Keep a seed row for the mock's shared defaults; it is not shown in the current DOM.
    await page.evaluate(()=>window.rows.push({id:'seed',family:'MANUAL',client_id:null,status:'OPEN',created_at:'2026-12-03',created_by:1,creator_name:'Администратор',priority:'NORMAL',result:''}));
    await page.locator('#taskCreate').click();await page.locator('[name=due_date]').fill('2026-12-03');await page.locator('[name=description]').fill('Новая задача всем');
    await page.locator('#taskComposer [type=submit]').click();assert.match(await page.locator('#newTaskMessage').innerText(),/Выберите/);
    for(const id of [3,4,6])await page.locator(`[name=assignee_ids][value="${id}"]`).check();
    if(process.env.TASK_PREVIEW_DIR)await page.screenshot({path:path.join(process.env.TASK_PREVIEW_DIR,'manual-create-'+role+'.png'),fullPage:true});
    await page.evaluate(()=>window.hold=true);await page.locator('#taskComposer [type=submit]').click();
    await page.waitForFunction(()=>typeof window.releaseSave==='function');assert.equal(await page.locator('#taskComposer [type=submit]').isDisabled(),true);
    await page.evaluate(()=>document.querySelector('#taskNew').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true})));
    assert.equal(await page.evaluate(()=>window.calls.filter(c=>c.method==='POST').length),1);
    await page.evaluate(()=>window.releaseSave());await page.locator('[data-task="created-3"]').waitFor();
    assert.equal(await page.locator('[data-task^="created-"]').count(),3);
    assert.match(await page.locator('[data-task="created-3"]').innerText(),/Сегодня/);
    const posted=await page.evaluate(()=>window.calls.find(c=>c.method==='POST').body);assert.deepEqual(posted.assignee_ids,[3,4,6]);
   }
   assert.deepEqual(errors,[]);await page.close();
  }
  console.log('PASS: manual task UI for admin/supervisor/manager, modal, active multi-select, calendar, save/cancel, edit, confirm delete, deadlines, immutable assignee, repeated status and double-submit guard');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exit(1);});
