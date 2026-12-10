import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { test, expect, assertTextContrast, assertDialogControls, choose } from './helpers.js';

test('navigation, contextual help, notifications, refresh and logout use visible controls', async ({ page }) => {
    test.setTimeout(300000);
    await page.addInitScript(()=>{
        window.__notificationTones=[];
        const create=AudioContext.prototype.createOscillator;
        AudioContext.prototype.createOscillator=function(){
            const node=create.call(this),start=node.start.bind(node);
            window.__notificationContext=this;
            node.start=at=>{window.__notificationTones.push({frequency:node.frequency.value,state:this.state,at});return start(at);};
            return node;
        };
    });
    await page.setViewportSize({width:1920,height:1080});
    await page.getByRole('button',{name:'Open REQ-E2E-1',exact:true}).click();
    await expect(page.locator('dialog.ticket-drawer')).toBeVisible();
    await page.evaluate(()=>{
        window.__pickerAfterNavigation=false;
        document.addEventListener('livewire:navigated',()=>{
            const interact=()=>{
                const shell=document.querySelector('.desk-shell');
                const control=document.querySelector('.language-switcher .ts-control');
                if(!control || shell?.inert || shell?.workspaceRefreshing) return requestAnimationFrame(interact);
                control.dispatchEvent(new PointerEvent('pointerdown',{bubbles:true}));
                control.click();
                requestAnimationFrame(()=>requestAnimationFrame(()=>{window.__pickerAfterNavigation=true;}));
            };
            requestAnimationFrame(interact);
        },{once:true});
    });
    await page.getByRole('button',{name:'Close ticket',exact:true}).click();
    await page.waitForFunction(()=>window.__pickerAfterNavigation===true,null,{timeout:10000});
    await page.evaluate(()=>delete window.__pickerAfterNavigation);
    const languagePicker=page.locator('.language-switcher .select-field');
    await expect.poll(()=>languagePicker.evaluate(node=>node.picker.isOpen),'Navigation must preserve a newly opened picker').toBe(true);
    await expect(languagePicker.locator('.ts-control input')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(languagePicker.locator('.ts-dropdown')).not.toBeVisible();
    for (const [name, path] of [['Tickets','tickets'],['Reminders','reminders'],['Investigations','qa'],['Actions','actions'],['Drafts','reviews'],['Settings','settings'],['Today','dashboard']]) {
        await page.locator('.desk-sidebar').getByRole('link',{name:new RegExp(`^${name}`)}).click();
        await expect(page).toHaveURL(new RegExp(path==='dashboard'?'/dashboard':`/desk/${path}`));
        await expect(page.locator('.main-content h1')).toBeVisible();
        const main=await page.locator('.main-content').boundingBox();
        expect(main.width).toBeLessThanOrEqual(1440);
        const inset=await page.locator('.main-content').evaluate(node=>parseFloat(getComputedStyle(node).paddingLeft));
        const crumb=await page.locator('.breadcrumb').boundingBox();
        expect(crumb.x).toBeCloseTo(main.x+inset,0);
        expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(1920);
        const help = page.locator('.main-content .info-button:visible');
        for (let index=0; index<await help.count(); index++) {
            const button=help.nth(index);
            const target=await button.getAttribute('popovertarget');
            await button.click();
            const explanation=page.locator(`#${target}`);
            await expect(explanation).toBeVisible();
            await expect(explanation.locator('h3')).not.toBeEmpty();
            await explanation.getByRole('button',{name:'Got it',exact:true}).click();
            await expect(explanation).not.toBeVisible();
        }
        await page.getByRole('button',{name:/^(Open shortcuts|Find a ticket)$/,exact:true}).click();
        await expect(page.getByRole('dialog',{name:'Shortcuts & suggestions'})).toBeVisible();
        if(name === 'Reminders') await expect(page.locator('.shortcuts-dialog [data-shortcut-kind=queue],.shortcuts-dialog [data-shortcut-kind=investigation]')).toHaveCount(0);
        if(name === 'Settings') await expect(page.locator('.shortcuts-dialog .shortcut-run:not([data-shortcut-kind=settings-action])')).toHaveCount(0);
        if(name === 'Investigations') await expect(page.locator('.shortcuts-dialog [data-shortcut-kind=reminder]')).toHaveCount(0);
        await page.getByRole('button',{name:'Close shortcuts',exact:true}).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
    }
    await page.locator('.sidebar-tools>summary').click();
    await page.locator('.sidebar-tools').getByRole('link',{name:'Reports',exact:true}).click();
    await expect(page).toHaveURL(/\/desk\/reports$/);
    await expect(page.locator('.sidebar-tools')).toHaveAttribute('open','');
    await page.locator('.sidebar-tools').getByRole('link',{name:'Activity',exact:true}).click();
    await expect(page).toHaveURL(/\/desk\/activity$/);
    await page.locator('.sidebar-tools').getByRole('link',{name:'Reports',exact:true}).click();
    for(const period of [7,30,90]) {
        await choose(page,'Review period',`Last ${period} days`);
        const exported=page.waitForEvent('download');
        await page.getByRole('button',{name:'Export review summary ↓',exact:true}).click();
        const report=JSON.parse(readFileSync(await (await exported).path(),'utf8'));
        expect(report.period_days).toBe(period);
        const created=page.locator('.stat-card').filter({has:page.getByText('Created in period',{exact:true})}).locator('.stat-value');
        await expect(created).toHaveText(period === 7 ? '0' : '25');
    }
    await page.goto('/dashboard');
    await page.setViewportSize({width:1280,height:720});
    await page.locator('.reminder-bell').click();
    await expect(page.locator('#reminder-notifications')).toContainText('No reminders need attention');
    const sound=page.getByRole('switch',{name:'Notification sound',exact:true});
    await expect(sound).toHaveAttribute('aria-checked','true');
    expect(await page.evaluate(()=>window.__notificationTones)).toEqual([]);
    const refresh=()=>page.evaluate(()=>window.Livewire.find(document.querySelector('.desk-shell').getAttribute('wire:id')).$refresh());
    execFileSync('php',['-r',"require 'tests/Browser/bootstrap.php'; App\\Models\\PersonalReminder::create(['title'=>'Sound check one','status'=>'open','due_at'=>now()->subMinute()]);"],{stdio:'pipe'});
    await refresh();
    await expect(page.locator('.reminder-bell>span')).toHaveText('1');
    await expect.poll(()=>page.evaluate(()=>window.__notificationTones.length)).toBe(2);
    expect(await page.evaluate(()=>window.__notificationTones.map(tone=>tone.frequency))).toEqual([660,880]);
    expect(await page.evaluate(()=>window.__notificationTones.every(tone=>tone.state==='running'))).toBe(true);
    await refresh();
    expect(await page.evaluate(()=>window.__notificationTones.length)).toBe(2);
    execFileSync('php',['-r',"require 'tests/Browser/bootstrap.php'; App\\Models\\PersonalReminder::where('title','Sound check one')->update(['due_at'=>now()->subMinutes(2)]);"],{stdio:'pipe'});
    await refresh();
    await expect(page.locator('.reminder-bell>span')).toHaveText('1');
    await expect.poll(()=>page.evaluate(()=>window.__notificationTones.length)).toBe(4);
    await sound.click();
    await expect(sound).toHaveAttribute('aria-checked','false');
    execFileSync('php',['-r',"require 'tests/Browser/bootstrap.php'; App\\Models\\PersonalReminder::create(['title'=>'Sound check two','status'=>'open','due_at'=>now()->subMinute()]);"],{stdio:'pipe'});
    await refresh();
    expect(await page.evaluate(()=>window.__notificationTones.length)).toBe(4);
    await page.reload();
    await page.locator('.reminder-bell').click();
    await expect(sound).toHaveAttribute('aria-checked','false');
    expect(await page.evaluate(()=>window.__notificationTones)).toEqual([]);
    await sound.focus();await page.keyboard.press('Space');
    await expect(sound).toHaveAttribute('aria-checked','true');
    await expect.poll(()=>page.evaluate(()=>window.__notificationTones.length)).toBe(2);
    await refresh();
    expect(await page.evaluate(()=>window.__notificationTones.length)).toBe(2);
    await page.reload();
    await page.locator('.reminder-bell').click();
    await expect(sound).toHaveAttribute('aria-checked','true');
    expect(await page.evaluate(()=>window.__notificationTones)).toEqual([]);
    await page.reload();
    execFileSync('php',['-r',"require 'tests/Browser/bootstrap.php'; App\\Models\\PersonalReminder::create(['title'=>'Sound check queued','status'=>'open','due_at'=>now()->subMinute()]);"],{stdio:'pipe'});
    await refresh();
    await expect(page.locator('.reminder-bell>span')).toHaveText('3');
    execFileSync('php',['-r',"require 'tests/Browser/bootstrap.php'; App\\Models\\PersonalReminder::where('title','Sound check queued')->update(['status'=>'completed']);"],{stdio:'pipe'});
    await refresh();
    await expect(page.locator('.reminder-bell>span')).toHaveText('2');
    await page.locator('.reminder-bell').click();
    await expect(page.locator('#reminder-notifications [role=status]')).not.toBeVisible();
    expect(await page.evaluate(()=>window.__notificationTones)).toEqual([]);
    await sound.click();await sound.click();
    await expect.poll(()=>page.evaluate(()=>window.__notificationTones.length)).toBe(2);
    await page.evaluate(async()=>{
        await window.__notificationContext.suspend();
        const resume=AudioContext.prototype.resume;
        window.__restoreNotificationAudio=()=>{AudioContext.prototype.resume=resume;};
        AudioContext.prototype.resume=()=>Promise.reject(new Error('Synthetic audio permission refusal'));
    });
    await sound.click();await sound.click();
    await expect(page.locator('.copy-notice:popover-open')).toContainText('Sound could not start.');
    await page.evaluate(()=>{window.__restoreNotificationAudio();delete window.__restoreNotificationAudio;});
    await sound.click();await sound.click();
    await expect(sound).toHaveAttribute('aria-checked','true');
    await page.locator('.copy-notice').getByRole('button',{name:'Dismiss notification',exact:true}).click();
    await expect(page.locator('#reminder-notifications')).not.toBeVisible();
    await page.locator('.reminder-bell').click();
    execFileSync('php',['-r',"require 'tests/Browser/bootstrap.php'; App\\Models\\PersonalReminder::whereIn('title',['Sound check one','Sound check two','Sound check queued'])->delete();"],{stdio:'pipe'});
    await refresh();
    await page.getByRole('button',{name:'Close notifications',exact:true}).click();
    await expect(page.locator('#reminder-notifications')).not.toBeVisible();
    await page.getByRole('button',{name:'Refresh',exact:true}).click();
    await expect(page.getByRole('status').filter({hasText:'Refresh queued'})).toBeVisible();
    await page.getByRole('button',{name:'Dismiss notification',exact:true}).click();
    await expect(page.getByRole('status').filter({hasText:'Refresh queued'})).toHaveCount(0);
    await page.keyboard.press('ControlOrMeta+k');
    await expect(page.getByRole('dialog',{name:'Shortcuts & suggestions'})).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    const nativeConfirmations=[];
    page.on('dialog',async dialog=>{nativeConfirmations.push(dialog.type());await dialog.dismiss();});
    const actionCalls=[];
    page.on('request',request=>{if(new URL(request.url()).pathname.endsWith('/update'))for(const component of request.postDataJSON()?.components || [])actionCalls.push(...(component.calls || []).map(call=>call.method));});
    await page.goto('/desk/tickets');
    await page.getByText('Views & search options',{exact:true}).click();
    await page.getByLabel('Saved view name',{exact:true}).fill('Confirmation check');
    await page.getByRole('button',{name:'Save view',exact:true}).click();
    await expect(page.getByRole('button',{name:'Confirmation check',exact:true})).toBeVisible();
    for(const locale of ['en','de']) {
        const labels=JSON.parse(readFileSync(`lang/${locale}.json`,'utf8'));
        if(locale==='de') {
            await page.locator('.language-switcher .ts-control').click();
            await page.locator('.language-switcher .option[data-value=de]').click();
            await expect(page.locator('html')).toHaveAttribute('lang','de');
        }
        for(const width of [1440,1024,768,390]) {
            await page.setViewportSize({width,height:1000});
            await page.emulateMedia({reducedMotion:width===390?'reduce':'no-preference'});
            await page.goto('/desk/settings');
            for(const status of [401,419,500]) {
                test.info().annotations.push({type:'expected-http',description:String(status)});
                const fail=route=>route.request().postDataJSON()?.components?.some(component=>component.calls?.some(call=>call.method==='saveCodexWorkspace')) ? route.fulfill({status,body:'{}'}) : route.continue();
                await page.route('**/livewire*/update',fail);
                await page.locator('form[wire\\:submit="saveCodexWorkspace"] button').click();
                const alert=page.locator('.feedback-banner[role=alert]:visible');
                await expect(alert).toContainText(status===401?'AUTH_REQUIRED':status===419?'SESSION_EXPIRED':'ACTION_FAILED');
                const signIn=alert.getByRole('link',{name:labels['Sign in again'],exact:true});
                if(status===500) await expect(signIn).not.toBeVisible();
                else {
                    await expect(signIn).toHaveAttribute('href',/\/login$/);
                    await signIn.focus();
                    await expect(signIn).toBeFocused();
                    await assertTextContrast(page);
                    await test.info().attach(`sign-in-${locale}-${width}-${status}.png`,{body:await alert.screenshot({animations:'disabled'}),contentType:'image/png'});
                }
                await alert.getByRole('button',{name:labels['Dismiss alert'],exact:true}).click();
                await expect(alert).not.toBeVisible();
                await page.unroute('**/livewire*/update',fail);
            }
            await page.locator('.reminder-bell').click();
            const notificationPanel=page.locator('#reminder-notifications');
            const soundSwitch=notificationPanel.getByRole('switch',{name:labels['Notification sound'],exact:true});
            await expect(soundSwitch).toHaveAttribute('aria-checked','true');
            await expect(soundSwitch).toHaveAttribute('title',labels['Mute notification sound']);
            const bounds=await notificationPanel.boundingBox(),control=await soundSwitch.boundingBox();
            expect(control.x).toBeGreaterThanOrEqual(bounds.x);
            expect(control.x+control.width).toBeLessThanOrEqual(bounds.x+bounds.width);
            await soundSwitch.focus();await page.keyboard.press('Space');
            await expect(soundSwitch).toHaveAttribute('aria-checked','false');
            await expect(soundSwitch).toHaveAttribute('title',labels['Enable notification sound']);
            await page.keyboard.press('Space');
            await expect(soundSwitch).toHaveAttribute('aria-checked','true');
            await page.mouse.move(0,0);
            await test.info().attach(`notification-sound-${locale}-${width}.png`,{body:await notificationPanel.screenshot({animations:'disabled'}),contentType:'image/png'});
            await assertTextContrast(page);
            await notificationPanel.getByRole('button',{name:labels['Close notifications'],exact:true}).click();
            await expect(notificationPanel).not.toBeVisible();
            const trigger=page.getByRole('button',{name:labels['Save smart analysis settings'],exact:true});
            await trigger.scrollIntoViewIfNeeded();
            const scroll=await page.evaluate(()=>scrollY);
            const overflow=await page.evaluate(()=>document.documentElement.style.overflow);
            await trigger.click();
            const confirmation=page.getByRole('alertdialog');
            await expect(confirmation).toBeVisible();
            await expect(confirmation).toHaveCSS('transform','none');
            await expect(confirmation.getByRole('heading')).toHaveText(labels['Save smart analysis settings']);
            await assertDialogControls(page,confirmation);
            await expect(confirmation.locator('.secondary')).toBeFocused();
            for(let step=0;step<4;step++){await page.keyboard.press('Tab');expect(await confirmation.evaluate(element=>element.contains(document.activeElement))).toBeTruthy();}
            await page.keyboard.press('ControlOrMeta+k');
            await expect(page.locator('.shortcuts-dialog')).toHaveCount(0);
            await page.mouse.move(0,0);
            await expect(confirmation.locator('.primary')).toHaveCSS('translate','none');
            await expect(confirmation).toHaveScreenshot(`${locale}-${width}-confirmation.png`,{animations:'disabled',stylePath:'tests/Browser/dialog-screenshot.css'});
            await assertTextContrast(page);
            if(width===1440)await confirmation.locator('.secondary').click();
            else if(width===1024)await confirmation.getByRole('button',{name:labels['Close confirmation'],exact:true}).click();
            else if(width===768)await page.keyboard.press('Escape');
            else await page.mouse.click(2,2);
            await expect(confirmation).not.toBeVisible();
            await expect(trigger).toBeFocused();
            expect(await page.evaluate(()=>scrollY)).toBe(scroll);
            expect(await page.evaluate(()=>document.documentElement.style.overflow)).toBe(overflow);
            await page.goto('/desk/tickets');
            await page.getByText(labels['Views & search options'],{exact:true}).click();
            const deletion=page.getByRole('button',{name:labels['Delete saved view'],exact:true});
            await deletion.click();
            await assertDialogControls(page,confirmation);
            await expect(confirmation).toHaveClass(/is-destructive/);
            await expect(confirmation.locator('.secondary')).toBeFocused();
            await page.mouse.move(0,0);
            await expect(confirmation).toHaveCSS('transform','none');
            await expect(confirmation.locator('.primary')).toHaveCSS('translate','none');
            await expect(confirmation.locator('.primary')).toHaveCSS('background-color','rgb(150, 62, 48)');
            await expect(confirmation.locator('.primary')).toHaveCSS('border-color','rgb(150, 62, 48)');
            await expect(confirmation).toHaveScreenshot(`${locale}-${width}-confirmation-destructive.png`,{animations:'disabled',stylePath:'tests/Browser/dialog-screenshot.css'});
            await assertTextContrast(page);
            await page.keyboard.press('Enter');
            await expect(confirmation).not.toBeVisible();
            await expect(deletion).toBeFocused();
            await expect(page.getByRole('button',{name:'Confirmation check',exact:true})).toBeVisible();
        }
    }
    await page.goto('/desk/settings');
    const stale=page.locator('form[wire\\:submit="saveAutomaticAnalysis"]');
    await stale.getByRole('button',{name:"Analyseeinstellungen speichern",exact:true}).click();
    await expect(page.getByRole('alertdialog')).toBeVisible();
    for(let attempt=0;attempt<5;attempt++) {
        await page.getByRole('alertdialog').locator('.secondary').evaluate(button=>{
            button.click();
            document.querySelector('form[wire\\:submit="saveAutomaticAnalysis"]').requestSubmit();
        });
        await expect(page.getByRole('alertdialog')).toBeVisible();
        await expect(page.getByRole('alertdialog').locator('.secondary')).toBeFocused();
    }
    await page.getByRole('alertdialog').evaluate(dialog=>dialog.close());
    await expect(page.getByRole('alertdialog')).not.toBeVisible();
    await expect(stale.getByRole('button',{name:"Analyseeinstellungen speichern",exact:true})).toBeFocused();
    expect(await page.evaluate(()=>document.documentElement.style.overflow)).toBe('');
    await stale.getByRole('button',{name:"Analyseeinstellungen speichern",exact:true}).click();
    await expect(page.getByRole('alertdialog').locator('.secondary')).toBeFocused();
    await stale.evaluate(form=>form.setAttribute('wire:confirm','Changed while reviewing'));
    await page.getByRole('alertdialog').locator('.primary').click();
    await expect(page.getByRole('alertdialog')).not.toBeVisible();
    await expect(page.locator('.copy-notice:popover-open')).toContainText('Diese Aktion hat sich geändert');
    await stale.getByRole('button',{name:"Analyseeinstellungen speichern",exact:true}).click();
    await expect(page.getByRole('alertdialog')).toBeVisible();
    await stale.getByRole('button',{name:"Analyseeinstellungen speichern",exact:true}).evaluate(button=>button.disabled=true);
    await page.getByRole('alertdialog').locator('.primary').click();
    await expect(page.getByRole('alertdialog')).not.toBeVisible();
    await expect(page.locator('.copy-notice:popover-open')).toContainText('Diese Aktion hat sich geändert');
    await stale.getByRole('button',{name:"Analyseeinstellungen speichern",exact:true}).evaluate(button=>button.disabled=false);
    await stale.getByRole('button',{name:"Analyseeinstellungen speichern",exact:true}).click();
    await expect(page.getByRole('alertdialog')).toBeVisible();
    await stale.evaluate(form=>form.remove());
    await page.getByRole('alertdialog').locator('.primary').click();
    await expect(page.getByRole('alertdialog')).not.toBeVisible();
    await expect(page.locator('.copy-notice:popover-open')).toContainText('Diese Aktion hat sich geändert');
    expect(actionCalls.filter(method=>['saveAutomaticAnalysis','deleteView'].includes(method))).toEqual([]);
    expect(nativeConfirmations).toEqual([]);
    await page.locator('.language-switcher .ts-control').click();
    await page.locator('.language-switcher .option[data-value=en]').click();
    await expect(page.locator('html')).toHaveAttribute('lang','en');
    await page.setViewportSize({width:1440,height:1000});
    await page.getByRole('button',{name:'Log out',exact:true}).click();
    await expect(page).toHaveURL(/login/);
    execFileSync('php',['tests/Browser/seed.php','investigation-layout'],{stdio:'pipe'});
    await page.goto('/login');
    await page.evaluate(()=>localStorage.clear());
    await page.getByLabel('Owner email').fill('owner@example.test');
    await page.getByLabel('Password',{exact:true}).fill('browser-test-password');
    await page.getByRole('button',{name:'Log in',exact:true}).click();
    await expect(page).toHaveURL(/dashboard/);
    await page.goto('/desk/qa');
    const results=page.locator('.investigation-list-row');
    await expect(results).toHaveCount(4);
    const formatted=results.filter({hasText:'Link-rich saved findings'});
    await expect(formatted.locator('.investigation-excerpt')).toContainText('Additional display issue: On order 101');
    await expect(formatted.locator('.investigation-excerpt')).not.toContainText('**');
    await expect(formatted.locator('.investigation-excerpt')).not.toContainText('https://');
    await expect(formatted.locator('.badge')).toHaveClass(/danger/);
    await expect(results.filter({hasText:'Escaped preview content'}).locator('.investigation-excerpt')).toContainText('A bold result with & details and a readable link.');
    await expect(results.filter({hasText:'Empty saved result'}).locator('.investigation-excerpt')).toHaveCount(0);
    await expect(results.locator('img,script')).toHaveCount(0);
    for(const width of [1920,1440,1024,768,390]) {
        await page.setViewportSize({width,height:1000});
        const title=await page.locator('.investigations-panel .panel-title-row').boundingBox();
        const search=await page.locator('.investigation-library .search-input').boundingBox();
        const content=await formatted.locator('.investigation-content').boundingBox();
        expect(title.x).toBeCloseTo(search.x,0);
        expect(content.x).toBeCloseTo(search.x,0);
        const openButton=await formatted.getByRole('button',{name:'Open investigation',exact:true}).boundingBox();
        expect(openButton.height).toBeCloseTo(search.height,0);
        expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        expect(await formatted.evaluate(node=>node.scrollWidth-node.clientWidth)).toBeLessThanOrEqual(1);
        await assertTextContrast(page);
        await page.evaluate(()=>{document.activeElement?.blur();window.scrollTo(0,0);});
        await page.screenshot({path:`storage/framework/testing/local-audit/investigations-${width}.png`,fullPage:true});
    }
    await page.getByRole('textbox',{name:'Search investigations',exact:true}).fill('Link-rich');
    await expect(results).toHaveCount(1);
    await results.getByRole('button',{name:'Open investigation',exact:true}).click();
    await expect(page.locator('.ticket-drawer')).toBeVisible();
    await expect(page.locator('.ticket-drawer').getByRole('link',{name:'order 101',exact:true})).toHaveAttribute('href','https://example.test/order/101');
    await expect(page.locator('.ticket-drawer')).toContainText('Private evidence remains saved.');
    execFileSync('php',['tests/Browser/seed.php','visual','linked-mail'],{stdio:'pipe'});
    execFileSync('php',['-r',String.raw`require "tests/Browser/bootstrap.php"; $ticket=App\Models\Ticket::findOrFail(4);$person=['id'=>'1-2','fullName'=>'Stanimir Stoyanov','email'=>'developer@example.test'];$payload=$ticket->payload;$payload['customFields'][]=['name'=>'Assignee','value'=>$person];$ticket->update(['assignee'=>$person,'payload'=>$payload,'version'=>App\Services\YouTrack::version($payload)]);`],{stdio:'pipe'});
    await page.goto('/login');
    await page.evaluate(()=>localStorage.clear());
    await page.getByLabel('Owner email').fill('owner@example.test');
    await page.getByLabel('Password',{exact:true}).fill('browser-test-password');
    await page.getByRole('button',{name:'Log in',exact:true}).click();
    await expect(page).toHaveURL(/dashboard/);
    await page.setViewportSize({width:1440,height:1000});
    await page.context().grantPermissions(['clipboard-read','clipboard-write']);
    const assertCopied=async control=>{
        const text=(await control.innerText()).trim();
        const markup=await control.innerHTML();
        await control.click();
        await expect.poll(()=>page.evaluate(()=>navigator.clipboard.readText())).toBe(text);
        await expect(page.locator('.copy-notice:popover-open')).toContainText('Copied');
        expect(await control.innerHTML()).toBe(markup);
        await expect(control.locator('svg')).toHaveCount(0);
    };
    for(const [url,selector] of [
        ['/desk/tickets','.ticket-table .ticket-open'],
        ['/desk/reminders','.reminder-table .ticket-open'],
        ['/desk/qa','.investigation-list-row h3 .ticket-open'],
        ['/desk/actions?aiTab=analyze','.analysis-ticket .ticket-open'],
        ['/desk/actions?aiTab=suggestions','.ai-actions-table .ticket-open'],
        ['/dashboard?queue=standup','.standup-ticket .ticket-open'],
        ['/dashboard?view=day','.daily-ticket-group h3 .ticket-open'],
        ['/desk/activity','.table-scroll .ticket-open'],
    ]) {
        await page.goto(url);
        const opener=page.locator(selector).first();
        const title=await opener.getAttribute('title');
        const journalId=url.includes('view=day') ? await page.locator('.daily-workspace').getAttribute('wire:id') : null;
        if(journalId) await page.getByRole('textbox',{name:'Daily summary',exact:true}).fill('Unsaved daily context remains while reading a ticket.');
        await opener.hover();
        await expect(opener).toHaveCSS('text-decoration-line','underline');
        await opener.press('Enter');
        const workspace=page.locator('.ticket-drawer');
        await expect(workspace).toBeVisible();
        if(title?.startsWith('Open REQ-')) await expect(workspace.locator('.drawer-heading .ticket-identifier')).toContainText(title.match(/REQ-[A-Z0-9-]+/)[0]);
        for(const value of await workspace.locator('.drawer-heading .copyable-text').all()) await assertCopied(value);
        await assertCopied(workspace.locator('.drawer-title h2 .copyable-text'));
        await assertCopied(workspace.locator('.ticket-source-meta .copyable-text').first());
        if(url==='/desk/tickets') {
            await workspace.getByRole('button',{name:'Manage ticket',exact:true}).click();
            await workspace.getByRole('button',{name:'Mark activity reviewed',exact:true}).click();
            await expect(workspace.getByRole('status')).toContainText('Acknowledged the snapshot');
        }
        await expect(workspace).toBeVisible();
        await workspace.getByRole('button',{name:'Close ticket',exact:true}).click();
        await expect(workspace).not.toBeVisible();
        await expect(opener).toBeFocused();
        if(journalId) {
            await expect(page.locator('.daily-workspace')).toHaveAttribute('wire:id',journalId);
            await expect(page.getByRole('textbox',{name:'Daily summary',exact:true})).toContainText('Unsaved daily context remains while reading a ticket.');
            await page.getByRole('button',{name:'Save daily review',exact:true}).click();
            await expect(page.getByRole('status').filter({hasText:'Daily review saved locally.'})).toBeVisible();
        }
    }

    await page.goto('/desk/email');
    await page.getByRole('textbox',{name:'Search cached email',exact:true}).fill('no cached message matches');
    await expect(page.locator('.mail-row')).toHaveCount(0);
    await expect(page.getByText('No cached messages match this search',{exact:true})).toBeVisible();
    await expect(page.getByRole('link',{name:'Set up Gmail',exact:true})).toHaveCount(0);
    await page.getByRole('button',{name:'Clear search',exact:true}).click();
    await expect(page.locator('.mail-row')).toHaveCount(1);
    await page.getByRole('textbox',{name:'Search cached email',exact:true}).fill('another no-match query');
    await expect(page.locator('.mail-row')).toHaveCount(0);
    await page.getByRole('button',{name:'Clear email search',exact:true}).click();
    await expect(page.locator('.mail-row')).toHaveCount(1);
    await expect(page.getByRole('textbox',{name:'Search cached email',exact:true})).toBeFocused();
    await page.getByRole('textbox',{name:'Search cached email',exact:true}).fill('Cached ticket');
    await page.reload();
    await expect(page.getByRole('textbox',{name:'Search cached email',exact:true})).toHaveValue('Cached ticket');
    await expect(page.locator('.mail-row')).toHaveCount(1);
    await page.getByRole('button',{name:'Clear email search',exact:true}).click();
    await page.locator('.mail-open').filter({hasText:'Cached ticket discussion'}).click();
    await page.locator('.mail-link-tools>summary').click();
    await expect(page.getByRole('textbox',{name:'Existing ticket identifier',exact:true})).toBeVisible();
    await page.locator('.mail-link-tools>summary').click();
    const mailTicket=page.locator('.mail-detail .ticket-open');
    await mailTicket.click();
    await expect(page.locator('.ticket-drawer')).toBeVisible();
    await expect(page.locator('.drawer-heading .ticket-identifier')).toHaveText('REQ-E2E-1');
    await page.getByRole('button',{name:'Close ticket',exact:true}).click();
    await expect(mailTicket).toBeFocused();
    await assertCopied(page.locator('.mail-detail .message-meta .copyable-text').first());
    expect(nativeConfirmations).toEqual([]);
    await assertTextContrast(page);
    await page.screenshot({path:'storage/framework/testing/local-audit/cached-email.png',fullPage:true});

});
