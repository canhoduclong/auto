(() => {
    const purchaseReviews = document.getElementById('google-sheet-purchase-reviews');
    if (purchaseReviews) {
        document.querySelector('a[href="#google-sheet-purchase-reviews"]')?.addEventListener('click', () => {
            purchaseReviews.open = true;
        });
    }

    const sortPanel = document.querySelector('[data-report-sort]');
    if (sortPanel) {
        const list = sortPanel.querySelector('[data-sort-list]');
        const add = sortPanel.querySelector('[data-sort-add]');
        const rows = new Map(Array.from(list.children, row => [row.dataset.sortColumn, row]));
        const activeRows = () => Array.from(list.children).filter(row => !row.hidden);
        let draggedRow = null;

        function refreshSortControls() {
            const active = activeRows();
            active.forEach((row, index) => {
                row.querySelector('[data-sort-move="-1"]').disabled = index === 0;
                row.querySelector('[data-sort-move="1"]').disabled = index === active.length - 1;
            });
            for (const option of add.options) {
                if (option.value) option.disabled = !rows.get(option.value).hidden;
            }
            add.disabled = active.length === rows.size;
        }

        add.addEventListener('change', () => {
            const row = rows.get(add.value);
            if (!row) return;
            row.hidden = false;
            const direction = row.querySelector('select');
            direction.disabled = false;
            list.append(row);
            add.value = '';
            refreshSortControls();
            direction.focus();
        });

        list.addEventListener('click', event => {
            const button = event.target.closest('[data-sort-move], [data-sort-remove]');
            if (!button) return;
            const row = button.closest('[data-sort-column]');
            if (button.hasAttribute('data-sort-remove')) {
                row.hidden = true;
                row.querySelector('select').disabled = true;
                refreshSortControls();
                add.focus();
                return;
            }

            const active = activeRows();
            const direction = Number(button.dataset.sortMove);
            const neighbor = active[active.indexOf(row) + direction];
            if (!neighbor) return;
            if (direction < 0) neighbor.before(row);
            else neighbor.after(row);
            refreshSortControls();
            (button.disabled ? row.querySelector('select') : button).focus();
        });

        list.addEventListener('dragstart', event => {
            const handle = event.target.closest('[data-sort-handle]');
            if (!handle) return;
            draggedRow = handle.closest('[data-sort-column]');
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', draggedRow.dataset.sortColumn);
        });
        list.addEventListener('dragover', event => {
            if (draggedRow && event.target.closest('[data-sort-column]')) {
                event.preventDefault();
                event.dataTransfer.dropEffect = 'move';
            }
        });
        list.addEventListener('drop', event => {
            const target = event.target.closest('[data-sort-column]');
            if (!draggedRow || !target) return;
            event.preventDefault();
            if (target !== draggedRow) {
                const bounds = target.getBoundingClientRect();
                if (event.clientX < bounds.left + bounds.width / 2) target.before(draggedRow);
                else target.after(draggedRow);
                refreshSortControls();
            }
            draggedRow = null;
        });
        list.addEventListener('dragend', () => { draggedRow = null; });
        refreshSortControls();
    }

    const scope=document.getElementById('collection-scope');
    const toggleDates=()=>document.querySelectorAll('#collection-from,#collection-to').forEach(input=>{input.disabled=false;input.required=scope.value==='orders';});
    if (scope) { scope.addEventListener('change', toggleDates); toggleDates(); }
    document.querySelectorAll('[data-report-sheet-refresh]').forEach(form=>form.addEventListener('submit',()=>{const button=form.querySelector('button');button.disabled=true;button.textContent='Đang cập nhật…';}));
    document.addEventListener('click',event=>document.querySelectorAll('.collection-more[open]').forEach(menu=>{if(!menu.contains(event.target)||(event.target.closest('button,a')&&!event.target.closest('[data-collection-priority]')))menu.open=false;}));
    document.addEventListener('submit',async event=>{
        const form=event.target;
        if(!form.matches('[data-collection-priority]'))return;
        event.preventDefault();
        if(!event.submitter || form.dataset.saving==='1')return;
        const data=new FormData(form);data.set('stars',event.submitter.value);
        const status=form.querySelector('[role=status]');status.textContent='Đang lưu…';form.dataset.saving='1';
        const buttons=[...form.querySelectorAll('button')];buttons.forEach(button=>button.disabled=true);
        try{
            const response=await fetch(form.action,{method:'POST',body:data,headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
            let result;try{result=await response.json();}catch(_){throw new Error('Không lưu được. Vui lòng tải lại trang và thử lại.');}
            if(!response.ok)throw new Error(Object.values(result.errors||{}).flat()[0]||result.message||'Không lưu được mức ưu tiên.');
            const url=new URL(window.location.href);url.searchParams.set('page','1');url.hash='';window.location.assign(url);
        }catch(error){status.textContent=error.message;form.dataset.saving='0';buttons.forEach(button=>button.disabled=false);}
    });
    const money=value=>new Intl.NumberFormat('vi-VN').format(value);
    const parse=value=>{const text=value.trim().replace(/\s/g,'');if(!/^(?:\d+|\d{1,3}(?:\.\d{3})+)$/.test(text))return NaN;const number=Number(text.replace(/\./g,''));return Number.isSafeInteger(number)&&number>0&&number<=999999999999999?number:NaN;};
    const send=async(url,data)=>{
        const response=await fetch(url,{method:'POST',body:data,headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
        let result;try{result=await response.json();}catch(_){throw new Error('Không nhận được phản hồi. Vui lòng kiểm tra kết nối hoặc đăng nhập lại.');}
        if(!response.ok)throw new Error(Object.values(result.errors||{}).flat()[0]||result.message||'Không lưu được dữ liệu.');
        return result;
    };
    function showFirstReportPage() {
        const url = new URL(window.location.href);
        url.searchParams.delete('page');
        window.location.assign(url);
    }
    const bulk=document.querySelector('[data-collection-bulk]');
    if(bulk){
        const getBoxes=()=>[...document.querySelectorAll('[data-collection-select]:not(:disabled)')];
        let boxes=getBoxes();
        const all=document.querySelector('[data-collection-select-all]'),copy=bulk.querySelector('[data-bulk-copy]'),remindSelected=bulk.querySelector('[data-bulk-remind]'),status=bulk.querySelector('[data-bulk-status]');
        const copyReminded=bulk.querySelector('[data-copy-reminded]');
        const changeRecovery=bulk.querySelector('[data-bulk-recovery]');
        const discountExport=bulk.querySelector('[data-discount-export]');
        const discount=bulk.querySelector('[data-bulk-discount]');
        const discountDialog=bulk.querySelector('[data-bulk-discount-dialog]');
        const recoveryDialog=bulk.querySelector('[data-bulk-recovery-dialog]');
        const closePeriodic=bulk.querySelector('[data-bulk-close-periodic]');
        const periodicDialog=bulk.querySelector('[data-periodic-close-dialog]');
        const reminded=new Map(JSON.parse(bulk.querySelector('[data-reminded-copy-rows]')?.textContent||'[]').map(row=>[row.key,row]));
        let busy=false;
        const selected=()=>boxes.filter(box=>box.checked);
        const copyRow=box=>({
            ...box.dataset,
            trackedBalance:box.closest('tr').querySelector('[data-tracked-balance]')?.dataset.trackedBalance,
        });
        const update=()=>{
            const count=selected().length;
            bulk.querySelector('[data-selection-count]').textContent=`Đã chọn ${count} khách`;
            copy.disabled=busy||!count;remindSelected.disabled=busy||!count;
            if(closePeriodic)closePeriodic.disabled=busy||!count;
            if(changeRecovery)changeRecovery.disabled=busy||!count;
            if(discountExport){
                discountExport.disabled=busy;
                discountExport.textContent=count ? `Xuất Excel cho ${count} khách đã chọn` : 'Xuất Excel theo bộ lọc';
            }
            if(discount)discount.disabled=busy||!count;
            if(copyReminded)copyReminded.disabled=busy||!reminded.size;
            all.checked=boxes.length>0&&count===boxes.length;all.indeterminate=count>0&&count<boxes.length;all.disabled=busy||!boxes.length;
            boxes.forEach(box=>box.disabled=busy);
        };
        const daysLabel=value=>value===''?'Chưa rõ':Number(value)===0?'Hôm nay':Number(value)===1?'Hôm qua':`${value} ngày`;
        const lastPaymentDaysLabel=value=>value===''?'Chưa thanh toán':`${value} ngày`;
        document.addEventListener('change',event=>{
            if(event.target.matches('[data-collection-select]'))update();
        });
        document.addEventListener('debt-report-refreshed',event=>{
            boxes=getBoxes();
            reminded.clear();
            for(const row of event.detail)reminded.set(row.key,row);
            update();
        });
        if(discountDialog){
            const form=discountDialog.querySelector('form');
            const submit=form.querySelector('[type="submit"]');
            const cancel=form.querySelector('[data-bulk-discount-cancel]');
            const rows=form.querySelector('[data-bulk-discount-rows]');
            const total=form.querySelector('[data-bulk-discount-total]');
            const feedback=form.querySelector('[data-bulk-discount-status]');
            const money=new Intl.NumberFormat('vi-VN');
            let preview=[];
            let saving=false;

            async function requestDiscount(payload){
                const response=await fetch(form.action,{
                    method:'POST',
                    headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':form.elements._token.value},
                    body:JSON.stringify({report_source:bulk.dataset.source,...payload}),
                });
                const data=await response.json();
                if(!response.ok) throw new Error(data.message || 'Không thể cập nhật chiết khấu.');
                return data;
            }

            discount.addEventListener('click',async()=>{
                const targets=selected().map(box=>({identity:box.dataset.recoveryIdentity}));
                if(!targets.length)return;
                preview=[];
                form.reset();
                rows.replaceChildren();
                total.textContent='';
                feedback.textContent='Đang lấy số công nợ còn phải thu…';
                submit.disabled=cancel.disabled=true;
                discountDialog.showModal();
                try{
                    const data=await requestDiscount({mode:'preview',targets});
                    preview=data.items;
                    let amount=0n;
                    for(const item of preview){
                        const row=rows.insertRow();
                        row.insertCell().textContent=item.name;
                        const value=row.insertCell();
                        value.className='text-end text-nowrap';
                        value.textContent=`${money.format(item.amount)} đ`;
                        amount+=BigInt(item.amount);
                    }
                    total.textContent=`Tổng chiết khấu ${money.format(amount)} đ`;
                    feedback.textContent=amount>0n?'':'Các khách đã chọn không còn số tiền đủ điều kiện chiết khấu.';
                    submit.disabled=amount<=0n;
                }catch(error){
                    feedback.textContent=error.message;
                }finally{
                    cancel.disabled=false;
                }
            });
            cancel.addEventListener('click',()=>discountDialog.close());
            discountDialog.addEventListener('cancel',event=>{
                if(cancel.disabled)event.preventDefault();
            });
            form.addEventListener('submit',async event=>{
                event.preventDefault();
                if(saving||submit.disabled)return;
                saving=true;
                submit.disabled=cancel.disabled=true;
                const targets=preview.map(({identity,revision,amount})=>({identity,revision,amount}));
                try{
                    await requestDiscount({mode:'apply',targets,note:form.elements.note.value});
                    window.location.reload();
                }catch(error){
                    feedback.textContent=error.message;
                    cancel.disabled=false;
                    saving=false;
                }
            });
        }
        changeRecovery?.addEventListener('click',()=>{
            const targets=selected();
            if(!targets.length)return;
            const form=recoveryDialog.querySelector('form');
            form.reset();
            const fields=recoveryDialog.querySelector('[data-bulk-recovery-targets]');
            fields.replaceChildren();
            targets.forEach((box,index)=>{
                for(const [name,value] of Object.entries({identity:box.dataset.recoveryIdentity,version:box.dataset.recoveryVersion})){
                    const field=document.createElement('input');
                    field.type='hidden';
                    field.name=`targets[${index}][${name}]`;
                    field.value=value;
                    fields.append(field);
                }
            });
            recoveryDialog.querySelector('[data-bulk-recovery-count]').textContent=`Áp dụng cho ${targets.length} khách đã chọn.`;
            recoveryDialog.showModal();
        });
        recoveryDialog?.querySelector('[data-bulk-recovery-cancel]').addEventListener('click',()=>recoveryDialog.close());
        recoveryDialog?.querySelector('form').addEventListener('submit',event=>{
            event.currentTarget.querySelector('[type="submit"]').disabled=true;
        });
        closePeriodic?.addEventListener('click',()=>{
            const targets=selected();
            if(!targets.length)return;
            const fields=periodicDialog.querySelector('[data-periodic-close-targets]');
            fields.replaceChildren();
            for(const box of targets){
                const field=document.createElement('input');
                field.type='hidden';
                field.name='targets[]';
                field.value=box.dataset.customer ? `customer_${box.dataset.customer}` : `source_${box.dataset.key}`;
                fields.append(field);
            }
            periodicDialog.querySelector('[data-periodic-close-count]').textContent=`Chốt phiếu cho ${targets.length} khách đã chọn.`;
            periodicDialog.showModal();
        });
        periodicDialog?.querySelector('[data-periodic-close-cancel]').addEventListener('click',()=>periodicDialog.close());
        all.addEventListener('change',()=>{boxes.forEach(box=>box.checked=all.checked);update();});
        const copyContent=async(targets,alreadyReminded=false)=>{
            if(!targets.length)return;
            if(targets.some(row=>row.trackedBalance==null||row.trackedBalance===''||!Number.isFinite(Number(row.trackedBalance)))){
                status.textContent='Không chép được. Vui lòng tải lại báo cáo để lấy công nợ thực tế đang theo dõi.';
                return;
            }
            const saleGroups=new Map();
            targets.forEach(row=>{
                const key=row.saleKey||'unassigned';
                if(!saleGroups.has(key))saleGroups.set(key,{label:row.saleLabel||'Chưa phân công',rows:[]});
                saleGroups.get(key).rows.push(row);
            });
            const range=bulk.dataset.from&&bulk.dataset.to?`${bulk.dataset.from} – ${bulk.dataset.to}`:'';
            const title=`${alreadyReminded?'ĐÃ NHẮC CÔNG NỢ':'NHẮC CÔNG NỢ'} | ${range||bulk.dataset.date}`;
            const escape=value=>String(value).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
            const buildContent=rich=>{
                const text=value=>rich?escape(value):String(value);
                const bold=value=>rich?`<strong>${escape(value)}</strong>`:String(value);
                const total=targets.reduce((sum,row)=>sum+Number(row.trackedBalance),0);
                const lines=[`💰💰💰 ${bold(title)} 💰💰💰`, '',
                    `📌 ${bold(alreadyReminded?'Danh sách khách hàng đã được nhắc công nợ:':'Danh sách khách hàng cần theo dõi và thu hồi công nợ:')}`, ''];
                let index=0;
                saleGroups.forEach(group=>{
                    if(index>0)lines.push('');
                    lines.push(bold(`-----   ${group.label}   -----`));
                    group.rows.forEach(d=>{
                        const purchase=d.purchase?`${d.purchase} (${daysLabel(d.purchaseDays)})`:'Chưa có ngày mua';
                        lines.push(`${++index}. ${bold(d.name)}: ${bold(money(Number(d.trackedBalance))+'đ')} --- TTGN: ${bold(lastPaymentDaysLabel(d.paymentDays))} --- Đơn mới: ${text(purchase)}`);
                    });
                });
                lines.push('',`💰 TỔNG CÔNG NỢ THỰC TẾ ĐANG THEO DÕI: ${bold(money(total)+'đ')}`);
                if(range){
                    const available=targets.filter(row=>row.periodIncrease!=='');
                    const increase=available.reduce((sum,row)=>sum+Number(row.periodIncrease),0);
                    lines.push(`💰 CÔNG NỢ PHÁT SINH (${text(range)}): ${bold(available.length?money(increase)+'đ':'Chưa có dữ liệu')}`);
                    const top=available.filter(row=>Number(row.periodIncrease)>0).sort((a,b)=>Number(b.periodIncrease)-Number(a.periodIncrease)).slice(0,3);
                    if(top.length)lines.push('    • Khách phát sinh nhiều:',...top.map(row=>`    🔥 ${bold(row.name)}: ${bold(money(Number(row.periodIncrease))+' đ')}`));
                }
                lines.push('','🎯 ANH EM CẬP NHẬT CÔNG NỢ GIÚP  🦆💸');
                lines.push('', 'Ghi chú: TTGN - Thanh toán Gần Nhất');
                return lines.join(rich?'<br>':'\n');
            };
            const content=buildContent(false);
            try{
                if(navigator.clipboard&&window.isSecureContext){
                    if(typeof ClipboardItem!=='undefined'&&navigator.clipboard.write){
                        try{await navigator.clipboard.write([new ClipboardItem({
                            'text/plain':new Blob([content],{type:'text/plain'}),
                            'text/html':new Blob([buildContent(true)],{type:'text/html'})
                        })]);}catch(_){await navigator.clipboard.writeText(content);}
                    }else await navigator.clipboard.writeText(content);
                }
                else {
                    const area=document.createElement('textarea');area.value=content;area.style.position='fixed';area.style.opacity='0';document.body.appendChild(area);area.select();
                    const copied=document.execCommand('copy');area.remove();if(!copied)throw new Error();
                }
                status.textContent=alreadyReminded
                    ? `Đã chép ${targets.length} khách đã nhắc theo bộ lọc.`
                    : 'Đã chép nội dung của các khách đã chọn.';
            }catch(_){status.textContent='Không chép được. Vui lòng cho phép trình duyệt truy cập bộ nhớ tạm và thử lại.';}
        };
        copy.addEventListener('click',()=>copyContent(selected().map(copyRow)));
        copyReminded?.addEventListener('click',()=>copyContent([...reminded.values()],true));
        remindSelected.addEventListener('click',async()=>{
            const targets=selected();if(busy||!targets.length)return;
            busy=true;update();let success=0;const failures=[];
            for(const box of targets){
                status.textContent=`Đang ghi nhận ${success+failures.length+1}/${targets.length} khách…`;
                const data=new FormData();
                data.set('_token',document.querySelector('meta[name="csrf-token"]').content);
                data.set('report_source',bulk.dataset.source);data.set('source_key',box.dataset.key);data.set('customer_id',box.dataset.customer);
                data.set('request_id',box.dataset.requestId);data.set('target_amount',box.dataset.balance);data.set('channel','zalo');
                data.set('note', box.dataset.reminderNote);
                try{
                    await send(bulk.dataset.url,data);success++;
                    reminded.set(box.dataset.key,copyRow(box));
                    box.closest('tr').classList.add('collection-reminded-today');
                    const cell=box.closest('tr').querySelector('.collection-status');
                    let badge=cell.querySelector('[data-bulk-reminded-date]');
                    if(!badge){badge=document.createElement('div');badge.dataset.bulkRemindedDate='';cell.appendChild(badge);}
                    badge.textContent=`Đã nhắc ngày ${bulk.dataset.date}`;
                }catch(error){failures.push(`${box.dataset.name}: ${error.message}`);}
            }
            if (success === targets.length) {
                showFirstReportPage();
                return;
            }
            busy=false;update();
            status.textContent=`Đã ghi nhận ${success}/${targets.length} khách.${failures.length?' Chưa ghi nhận: '+failures.join('; '):''}`;
        });
        update();
    }
    const rowIdentity=box=>box.dataset.customer?('customer_'+box.dataset.customer):('source_'+box.dataset.key);

    async function refreshReportResults(){
        const url=new URL(window.location.href);
        const response=await fetch(url,{headers:{Accept:'application/json','X-Debt-Report-Refresh':'1'},cache:'no-store'});
        if(!response.ok)throw new Error();
        const result=await response.json();
        const selected=new Set([...document.querySelectorAll('[data-collection-select]:checked')].map(rowIdentity));
        const table=document.querySelector('[data-report-table]');
        const template=document.createElement('template');
        template.innerHTML=result.table;
        const nextTable=template.content.querySelector('[data-report-table]');
        template.innerHTML=result.summary;
        const nextSummary=template.content.querySelector('[data-report-summary]');
        if(!nextTable||!nextSummary)throw new Error();
        nextTable.querySelectorAll('[data-collection-select]:not(:disabled)').forEach(box=>{box.checked=selected.has(rowIdentity(box));});
        const scrollX=table.querySelector('.table-responsive').scrollLeft;
        const scrollY=window.scrollY;
        table.replaceWith(nextTable);
        document.querySelector('[data-report-summary]').replaceWith(nextSummary);
        nextTable.querySelector('.table-responsive').scrollLeft=scrollX;
        window.scrollTo({top:scrollY,behavior:'instant'});
        if(Number(url.searchParams.get('page')||1)!==result.page){
            url.searchParams.set('page',result.page);
            window.history.replaceState(window.history.state,'',url);
        }
        const countFormat=new Intl.NumberFormat('vi-VN');
        document.querySelectorAll('[data-recovery-tab-count]').forEach(badge=>{
            badge.textContent=countFormat.format(result.recoveryTabCounts[badge.dataset.recoveryTabCount]);
        });
        bulk.dataset.from=result.from;
        bulk.dataset.to=result.to;
        document.dispatchEvent(new CustomEvent('debt-report-refreshed',{detail:result.reminded}));
    }

    if(bulk){
        document.addEventListener('debt-report-balance-saved',async event=>{
            const status=bulk.querySelector('[data-bulk-status]');
            status.textContent=event.detail+' Đang cập nhật báo cáo…';
            try{
                await refreshReportResults();
                status.textContent=event.detail;
            }catch(_){
                status.textContent=event.detail+' Chưa làm mới được danh sách. Vui lòng tải lại báo cáo.';
            }
        });
    }

    const recoveryDialog=document.getElementById('debt-recovery-dialog');
    if(bulk&&recoveryDialog){
        const form=recoveryDialog.querySelector('form');
        const save=form.querySelector('[type=submit]');
        const close=form.querySelector('[data-recovery-close]');
        const error=form.querySelector('[data-recovery-error]');
        const status=bulk.querySelector('[data-bulk-status]');
        recoveryDialog.addEventListener('cancel',event=>{if(save.disabled)event.preventDefault();});
        form.addEventListener('submit',async event=>{
            event.preventDefault();
            if(save.disabled)return;
            save.disabled=true;
            close.disabled=true;
            error.hidden=true;
            try{
                const result=await send(form.action,new FormData(form));
                const recovery=result.recovery;
                const customer=form.elements.customer_id.value;
                const key=form.elements.source_key.value;
                const buttons=[...document.querySelectorAll('[data-report-table] .debt-recovery-button')]
                    .filter(button=>customer?button.dataset.customer===customer:button.dataset.key===key);
                for(const button of buttons){
                    Object.assign(button.dataset,{status:recovery.status,note:recovery.note,version:recovery.version});
                    const badge=button.closest('tr').querySelector('[data-recovery-badge]');
                    badge.textContent=recovery.label;
                    badge.classList.toggle('d-none',recovery.status==='normal');
                }
                recoveryDialog.close();
                status.textContent=result.message;

                if(bulk.dataset.recoveryFilter!=='all'&&bulk.dataset.recoveryFilter!==recovery.status){
                    try{await refreshReportResults();}
                    catch(_){
                        status.textContent=result.message+' Chưa làm mới được danh sách. Vui lòng tải lại báo cáo.';
                    }
                }
            }catch(failure){
                error.textContent=failure.message;
                error.hidden=false;
            }finally{
                save.disabled=false;
                close.disabled=false;
            }
        });
    }

    const remind=document.getElementById('collection-remind-dialog'),remindForm=remind.querySelector('form'),remindSave=remindForm.querySelector('[type=submit]'),remindClose=remind.querySelector('[data-collection-close]'),remindError=remind.querySelector('[role=alert]');
    document.addEventListener('click',event=>{
        const button=event.target.closest('.collection-remind');
        if(!button)return;
        remindForm.reset();remindError.hidden=true;
        remindForm.elements.report_source.value=button.dataset.reportSource||'sheet';remindForm.elements.source_key.value=button.dataset.key;remindForm.elements.customer_id.value=button.dataset.customer;remindForm.elements.request_id.value=button.dataset.requestId;
        remindForm.elements.note.value = button.dataset.reminderNote || '';
        remindForm.elements.target_amount.value=money(Number(button.dataset.balance));remindForm.elements.target_amount.setCustomValidity('');
        remind.querySelector('[data-collection-name]').textContent=button.dataset.name;remind.showModal();
    });
    remindClose.addEventListener('click',()=>remind.close());remind.addEventListener('cancel',event=>{if(remindSave.disabled)event.preventDefault();});
    remindForm.elements.target_amount.addEventListener('input',()=>remindForm.elements.target_amount.setCustomValidity(''));
    remindForm.addEventListener('submit',async event=>{
        event.preventDefault();const amount=parse(remindForm.elements.target_amount.value);
        remindForm.elements.target_amount.setCustomValidity(Number.isNaN(amount)?'Nhập số tiền nguyên lớn hơn 0.':'');
        if(remindSave.disabled||!remindForm.reportValidity())return;
        remindSave.disabled=true;remindClose.disabled=true;remindError.hidden=true;
        try{const data=new FormData(remindForm);data.set('target_amount',String(amount));await send(remindForm.action,data);showFirstReportPage();}
        catch(failure){remindError.textContent=failure.message;remindError.hidden=false;remindSave.disabled=false;remindClose.disabled=false;}
    });
    const history=document.getElementById('collection-history-dialog'),historyContent=history.querySelector('[data-history-content]'),historyError=history.querySelector('[data-history-error]'),historyClose=history.querySelector('[data-history-close]');
    let historyUrl='',abort,sequence=0,historyDirty=false,historyBusy=false;
    const loadHistory=async url=>{
        if(abort)abort.abort();abort=new AbortController();const current=++sequence;historyUrl=url;
        historyError.hidden=true;historyContent.textContent='Đang tải lịch sử…';
        try{const response=await fetch(url,{signal:abort.signal,headers:{Accept:'application/json'}});const result=await response.json();if(!response.ok)throw new Error(result.message||'Không tải được lịch sử.');if(current!==sequence||!history.open)return;historyContent.innerHTML=result.html;}
        catch(failure){if(failure.name!=='AbortError'&&current===sequence){historyContent.textContent='';historyError.textContent=failure.message;historyError.hidden=false;}}
    };
    document.addEventListener('click',event=>{
        const button=event.target.closest('.collection-history');
        if(!button)return;
        const url=new URL(history.dataset.url,window.location.origin);url.searchParams.set('report_source',button.dataset.reportSource||history.dataset.reportSource||'sheet');if(button.dataset.key)url.searchParams.set('source_key',button.dataset.key);if(button.dataset.customer)url.searchParams.set('customer_id',button.dataset.customer);
        historyDirty=false;history.querySelector('[data-history-name]').textContent=button.dataset.name;history.showModal();loadHistory(url.toString());
    });
    historyClose.addEventListener('click',()=>history.close());history.addEventListener('cancel',event=>{if(historyBusy)event.preventDefault();});
    history.addEventListener('close',()=>{if(abort)abort.abort();sequence++;if(historyDirty)window.location.reload();});
    historyContent.addEventListener('click',event=>{const link=event.target.closest('[data-history-pagination] a');if(!link)return;event.preventDefault();if(!historyBusy)loadHistory(link.href);});
    historyContent.addEventListener('submit',async event=>{
        const form=event.target.closest('[data-collection-event]');if(!form)return;event.preventDefault();if(historyBusy||!form.reportValidity())return;
        const data=new FormData(form);const promised=form.elements.promised_amount;
        if(promised&&promised.value.trim()){
            const amount=parse(promised.value);if(Number.isNaN(amount)){promised.setCustomValidity('Nhập số tiền nguyên lớn hơn 0.');promised.reportValidity();promised.addEventListener('input',()=>promised.setCustomValidity(''),{once:true});return;}data.set('promised_amount',String(amount));
        }
        historyBusy=true;historyClose.disabled=true;historyError.hidden=true;historyContent.querySelectorAll('[type=submit]').forEach(button=>button.disabled=true);
        try{await send(form.action,data);historyDirty=true;await loadHistory(historyUrl);}
        catch(failure){historyError.textContent=failure.message;historyError.hidden=false;}
        finally{historyBusy=false;historyClose.disabled=false;historyContent.querySelectorAll('[type=submit]').forEach(button=>button.disabled=false);}
    });
})();
