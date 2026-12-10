import { test as base, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';

export const test = base.extend({
    page: async ({ page }, use, testInfo) => {
        execFileSync('php', ['tests/Browser/seed.php'], { stdio: 'pipe' });
        const errors = [];
        const failedResponses = [];
        const consoleErrors = [];
        page.on('response', response => { if (response.status() >= 400) failedResponses.push({status: response.status(), url: response.url()}); });
        page.on('console', message => { if (message.type() === 'error') consoleErrors.push(message.text()); });
        await page.context().route(url => !['127.0.0.1','localhost'].includes(url.hostname), route => route.abort('blockedbyclient'));
        page.on('pageerror', error => errors.push(error.message));
        await page.goto('/login');
        await page.getByLabel('Owner email').fill('owner@example.test');
        await page.getByLabel('Password', { exact: true }).fill('browser-test-password');
        await page.getByRole('button', { name: 'Log in', exact: true }).click();
        await expect(page).toHaveURL(/dashboard/);
        await use(page);
        expect(errors, 'Unexpected frontend exceptions').toEqual([]);
        const expected = testInfo.annotations.filter(item=>item.type==='expected-http').map(item=>Number(item.description));
        expect(failedResponses.filter(item=>!expected.includes(item.status)), 'Unexpected failed HTTP responses').toEqual([]);
        expect(consoleErrors.filter(message=>!expected.some(status=>message.includes(String(status)))), 'Unexpected console errors').toEqual([]);
        const broken = await page.locator('img').evaluateAll(images=>images.filter(image=>image.getClientRects().length && image.complete && image.naturalWidth===0).map(image=>image.src));
        expect(broken, 'Unexpected broken visible images').toEqual([]);
    },
});
export { expect };

export async function rejectSubmit(page, button, method) {
    test.info().annotations.push({type:'expected-http',description:'503'});
    let rejected=false, release;
    const responseGate=new Promise(resolve=>release=resolve);
    const fail=async route=>{
        if(!rejected && route.request().postDataJSON()?.components?.some(component=>(component.calls||[]).some(call=>call.method===method))) {
            rejected=true;
            await responseGate;
            return route.fulfill({status:503,body:'{}'});
        }
        return route.continue();
    };
    await page.route('**/livewire*/update',fail);
    try {
        await button.click();
        await expect.poll(()=>rejected).toBe(true);
        await expect(button,'Native form submission still prevents duplicate clicks').toBeDisabled();
        release();
        await expect(page.getByRole('alert').filter({hasText:'CONNECTION_FAILED'})).toBeVisible();
        expect(rejected).toBe(true);
        await expect(button,'Failed submits release controls for an explicit retry').toBeEnabled();
    } finally { release(); await page.unroute('**/livewire*/update',fail); }
}

export async function choose(page, label, text) {
    const control = page.locator('.select-field:visible').filter({ has: page.locator('.field-heading>label', { hasText: label }) }).first();
    await expect(control.locator('select option').filter({hasText:text}).first()).toBeAttached();
    await assertDropdown(page,control);
    await control.locator('.ts-control').click();
    const input = control.locator('.ts-control input');
    await input.fill(text);
    await expect.poll(()=>control.evaluate(node=>{const input=node.querySelector('.ts-control').getBoundingClientRect(),popup=node.querySelector('.ts-dropdown').getBoundingClientRect();return Math.min(Math.abs(popup.bottom-input.top),Math.abs(popup.top-input.bottom));}),'A searched selection remains anchored').toBeLessThanOrEqual(10);
    await control.locator('.ts-dropdown .option').filter({ hasText: text }).first().click();
    if (!await control.locator('select').getAttribute('multiple').then(value => value !== null)) await expect(control.locator('.ts-dropdown')).not.toBeVisible();
}

export async function assertDropdown(page, field) {
    const control=field.locator('.ts-control');
    const input=control.locator('input');
    const trigger=await field.locator('select').getAttribute('multiple')!==null ? input : control;
    const popup=field.locator('.ts-dropdown');
    const disclosure=field.locator('xpath=ancestor::details[1]');
    const selected=await field.locator('select').evaluate(node=>Array.from(node.selectedOptions,option=>option.value).sort());
    await control.scrollIntoViewIfNeeded();
    if(await field.evaluate(node=>node.picker.isOpen)) await input.focus();
    else {
        await expect(popup).not.toBeVisible();
        await trigger.click();
    }
    await expect(popup).toBeVisible();
    await expect(popup).toHaveCSS('opacity','1');
    const menuState=await field.evaluate(node=>({scroll:node.picker.dropdown_content.scrollTop,active:node.picker.activeOption?.dataset.value ?? null}));
    const anchor=()=>field.evaluate(node=>{const control=node.querySelector('.ts-control').getBoundingClientRect(),popup=node.querySelector('.ts-dropdown').getBoundingClientRect();return Math.min(Math.abs(popup.bottom-control.top),Math.abs(popup.top-control.bottom));});
    await expect.poll(anchor,'The popup is anchored to its input').toBeLessThanOrEqual(10);
    const match=await popup.locator('.option').count() ? await popup.locator('.option').first().textContent() : null;
    if(match) {
        await input.fill(match.trim());
        await expect(popup.locator('.option').first()).toBeVisible();
        await expect.poll(anchor,'Search result resizing keeps the popup anchored').toBeLessThanOrEqual(10);
    }
    await input.fill('__no_matching_option__');
    await expect(popup.locator('.no-results')).toBeVisible();
    await expect.poll(anchor,'An empty result list stays anchored').toBeLessThanOrEqual(10);
    await input.fill('');
    const available=await field.locator('select').evaluate(node=>[...new Set(Array.from(node.options).filter(option=>!option.disabled && (!node.multiple || !option.selected) && (option.value!=='' || option.textContent.trim()!=='')).map(option=>option.value))].sort());
    await expect.poll(()=>popup.locator('.option[data-selectable]').evaluateAll(options=>options.map(option=>option.dataset.value).sort()),'Clearing search restores every available option').toEqual(available);
    if(!available.length) await expect(popup.locator('.no-results')).toBeVisible();
    await expect.poll(anchor,'Clearing the search keeps the popup anchored').toBeLessThanOrEqual(10);
    expect(await field.locator('select').evaluate(node=>Array.from(node.selectedOptions,option=>option.value).sort()),'Searching must preserve selected values').toEqual(selected);
    const scroll=()=>field.evaluate(node=>{let parent=node.parentElement;while(parent && (!/(auto|scroll)/.test(getComputedStyle(parent).overflowY) || parent.scrollHeight<=parent.clientHeight))parent=parent.parentElement;return parent?.scrollTop ?? window.scrollY;});
    const before=await scroll();
    const list=popup.locator('.ts-dropdown-content');
    const wheelScrollable=await list.evaluate(node=>node.scrollHeight>node.clientHeight+1);
    if(wheelScrollable) {
        await list.evaluate(node=>node.scrollTop=0);
        await list.hover();
        await page.mouse.wheel(0,180);
        await expect.poll(()=>list.evaluate(node=>node.scrollTop),'The mouse wheel scrolls available choices').toBeGreaterThan(0);
        expect(await scroll(),'Wheel scrolling choices must not move the page or dialog').toBe(before);
    }
    const option=popup.locator('.option').last();
    if(await option.count()) {
        await option.scrollIntoViewIfNeeded();
        expect(await scroll(),'Options scroll independently of the dialog body').toBe(before);
        expect(await option.evaluate(node=>{const box=node.getBoundingClientRect();const hit=document.elementFromPoint(box.x+box.width/2,box.y+box.height/2);return hit===node||node.contains(hit);}), 'The visible option must receive pointer events').toBeTruthy();
    }
    if(wheelScrollable) {
        await list.hover();
        await page.mouse.wheel(0,240);
        await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
        expect(await scroll(),'Reaching the end of the choices must not scroll the page or dialog').toBe(before);
    }
    const box=await popup.boundingBox();
    const viewport=page.viewportSize();
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.y).toBeGreaterThanOrEqual(0);
    expect(box.x+box.width).toBeLessThanOrEqual(viewport.width+1);
    expect(box.y+box.height).toBeLessThanOrEqual(viewport.height+1);
    const parentScroll=await field.evaluate(node=>{
        let parent=node.parentElement;
        while(parent && (!/(auto|scroll)/.test(getComputedStyle(parent).overflowY) || parent.scrollHeight<=parent.clientHeight)) parent=parent.parentElement;
        const input=node.getBoundingClientRect(),bounds=parent?.getBoundingClientRect() || {top:0,bottom:innerHeight};
        const delta=input.top>(bounds.top+bounds.bottom)/2 ? 24 : -24;
        const before=parent?.scrollTop ?? scrollY;
        if(parent)parent.scrollTop+=delta;else window.scrollBy(0,delta);
        return {before,after:parent?.scrollTop ?? scrollY,parent:!!parent};
    });
    await expect(popup).toBeVisible();
    await expect.poll(anchor,'Scrolling the page or dialog keeps the popup anchored').toBeLessThanOrEqual(10);
    await field.evaluate((node,saved)=>{let parent=node.parentElement;while(parent && (!/(auto|scroll)/.test(getComputedStyle(parent).overflowY) || parent.scrollHeight<=parent.clientHeight))parent=parent.parentElement;if(saved.parent && parent)parent.scrollTop=saved.before;else window.scrollTo({top:saved.before,behavior:'instant'});},parentScroll);
    const clipped=await field.evaluate(node=>{
        let parent=node.parentElement;
        while(parent && (!/(auto|scroll)/.test(getComputedStyle(parent).overflowY) || parent.scrollHeight<=parent.clientHeight))parent=parent.parentElement;
        const control=node.querySelector('.ts-control'),rect=control.getBoundingClientRect(),clip=parent?.getBoundingClientRect() || {top:0,bottom:innerHeight};
        const before=parent?.scrollTop ?? scrollY,max=parent ? parent.scrollHeight-parent.clientHeight : document.documentElement.scrollHeight-innerHeight;
        const above=before+rect.bottom-clip.top+8,below=before+rect.top-clip.bottom-8;
        if(above<=max){if(parent)parent.scrollTop=above;else window.scrollTo({top:above,behavior:'instant'});}
        else if(below>=0){if(parent)parent.scrollTop=below;else window.scrollTo({top:below,behavior:'instant'});}
        const moved=control.getBoundingClientRect();
        return moved.bottom<=clip.top || moved.top>=clip.bottom;
    });
    if(clipped) await expect(popup,'A picker whose input scrolls out of view closes').not.toBeVisible();
    await field.evaluate((node,saved)=>{let parent=node.parentElement;while(parent && (!/(auto|scroll)/.test(getComputedStyle(parent).overflowY) || parent.scrollHeight<=parent.clientHeight))parent=parent.parentElement;if(saved.parent && parent)parent.scrollTop=saved.before;else window.scrollTo({top:saved.before,behavior:'instant'});},parentScroll);
    await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    if(await disclosure.count()) await expect(disclosure,'The containing options remain expanded').toHaveJSProperty('open',true);
    if(!await field.evaluate(node=>node.picker.isOpen)) {
        await expect(popup).not.toBeVisible();
        await control.scrollIntoViewIfNeeded();
        await trigger.click();
        await expect(popup).toBeVisible();
    }
    await page.mouse.move(0,0);
    await field.evaluate((node,state)=>{node.picker.setActiveOption(state.active===null ? null : node.picker.getOption(state.active),false);node.picker.dropdown_content.scrollTop=state.scroll;},menuState);
    await page.keyboard.press('Escape');
    await expect(popup).not.toBeVisible();
    expect(await field.evaluate(node=>node.contains(document.activeElement)), 'Closing the picker keeps focus in its control').toBeTruthy();
    if(await disclosure.count()) await expect(disclosure,'Escape closes the picker, not its containing options').toHaveJSProperty('open',true);
    const owner=field.locator('xpath=ancestor::*[@role="dialog" or self::dialog][1]');
    if(await owner.count()) await expect(owner).toBeVisible();
    const checks={field:await field.locator('select').getAttribute('id'),path:new URL(page.url()).pathname,search:true,emptyResults:true,searchCleared:true,selectionPreserved:true,wheelScroll:wheelScrollable ? true : 'not applicable',wheelBoundary:wheelScrollable ? true : 'not applicable',scrollAnchored:true,scrollChanged:parentScroll.before!==parentScroll.after,offscreenClosed:clipped ? true : 'not applicable',focusReturned:true};
    test.info().annotations.push({type:'picker-check',description:JSON.stringify(checks)});
    return checks;
}

export async function inspectLayout(page) {
    return page.evaluate(() => {
        const visible=node=>node.getClientRects().length && node.checkVisibility({checkVisibilityCSS:true});
        const issues=[];
        for(const badge of document.querySelectorAll('.badge')) {
            if(!visible(badge)) continue;
            const style=getComputedStyle(badge),box=badge.getBoundingClientRect();
            const walker=document.createTreeWalker(badge,NodeFilter.SHOW_TEXT);
            const lines=new Map();
            let node;
            while(node=walker.nextNode()) {
                if(!node.textContent.trim() || !visible(node.parentElement) || node.parentElement.closest('.sr-only,[aria-hidden=true]')) continue;
                const range=document.createRange();range.selectNodeContents(node);
                for(const rect of range.getClientRects()) {
                    const key=Math.round(rect.top),line=lines.get(key);
                    lines.set(key,{left:Math.min(line?.left ?? rect.left,rect.left),right:Math.max(line?.right ?? rect.right,rect.right)});
                }
            }
            const inset=parseFloat(style.paddingLeft)+parseFloat(style.paddingRight)+parseFloat(style.borderLeftWidth)+parseFloat(style.borderRightWidth);
            const textWidth=Math.max(0,...[...lines.values()].map(line=>line.right-line.left));
            if(lines.size===1 && textWidth && box.width>textWidth+inset+12) issues.push({kind:'stretched-badge',text:badge.textContent.trim(),width:box.width,textWidth,inset});
            if(box.right>badge.parentElement.getBoundingClientRect().right+1) issues.push({kind:'badge-overflow',text:badge.textContent.trim()});
        }
        for(const panel of document.querySelectorAll('.panel')) {
            const summary=panel.querySelector(':scope>.action-filter-options>summary'),heading=panel.querySelector(':scope>.panel-heading');
            if(summary && heading && visible(summary)) {
                const actual=summary.getBoundingClientRect().left+parseFloat(getComputedStyle(summary).paddingLeft),expected=heading.getBoundingClientRect().left+parseFloat(getComputedStyle(heading).paddingLeft);
                if(Math.abs(actual-expected)>1) issues.push({kind:'filter-inset',actual,expected});
            }
            const next=panel.nextElementSibling;
            if(!next?.matches('.panel') || !visible(panel) || !visible(next)) continue;
            const a=panel.getBoundingClientRect(),b=next.getBoundingClientRect();
            if(Math.min(a.right,b.right)-Math.max(a.left,b.left)>1 && b.top>=a.bottom-1 && b.top-a.bottom<15) issues.push({kind:'touching-panels',gap:b.top-a.bottom,text:next.textContent.trim().slice(0,70)});
        }
        if(innerWidth<=1200) for(const table of document.querySelectorAll('.ticket-table,.ai-actions-table,.reminder-table')) {
            if(!visible(table)) continue;
            const container=table.closest('.table-scroll');
            if(container && table.getBoundingClientRect().right>container.getBoundingClientRect().right+1) issues.push({kind:'list-overflow',table:table.className});
            const heading=table.closest('.panel')?.querySelector(':scope>.panel-heading,:scope>.ticket-list-heading');
            const cell=table.querySelector('tbody tr td:not([colspan])');
            if(heading && cell && getComputedStyle(cell.parentElement).display==='grid') {
                const expected=heading.getBoundingClientRect().left+parseFloat(getComputedStyle(heading).paddingLeft);
                if(Math.abs(cell.getBoundingClientRect().left-expected)>1) issues.push({kind:'card-inset',table:table.className,left:cell.getBoundingClientRect().left,expected});
            }

        }
        for(const cell of document.querySelectorAll('.reminder-table td:last-child')) {
            const actions=[...cell.querySelectorAll('button')].filter(visible).map(node=>node.getBoundingClientRect());
            for(let index=1;index<actions.length;index++) {
                const a=actions[index-1],b=actions[index];
                const sameRow=Math.min(a.bottom,b.bottom)-Math.max(a.top,b.top)>1;
                const gap=sameRow ? b.left-a.right : b.top-a.bottom;
                if(gap<7.5) issues.push({kind:'reminder-action-spacing',gap});
            }
        }
        for(const label of document.querySelectorAll('.dialog-body>.table-scroll+.checkbox-label')) {
            if(visible(label) && label.getBoundingClientRect().top-label.previousElementSibling.getBoundingClientRect().bottom<15) issues.push({kind:'confirmation-spacing',text:label.textContent.trim()});
        }
        return issues;
    });
}

export async function assertDialogControls(page, dialog) {
    const viewport=page.viewportSize();
    const height=Math.min(viewport.height,600);
    const fields=dialog.locator('.select-field:visible').filter({has:page.locator('select:not(:disabled)')});
    const active=await page.evaluateHandle(()=>document.activeElement);
    const bodies=dialog.locator('.dialog-body,.drawer-body,.ticket-layout');
    const scroll=await bodies.evaluateAll(nodes=>nodes.map(node=>node.scrollTop));
    await page.setViewportSize({...viewport,height});
    const box=await dialog.boundingBox();
    expect(box.y).toBeGreaterThanOrEqual(0);
    expect(box.y+box.height).toBeLessThanOrEqual(height+1);
    const pinned=await dialog.locator(':scope > .dialog-heading button:visible,:scope > .drawer-heading button:visible,:scope > header button:visible,:scope > .dialog-actions button:visible,:scope > .confirmation-heading button:visible,:scope > .confirmation-actions button:visible').evaluateAll(nodes=>nodes.map(node=>{const box=node.getBoundingClientRect();const hit=document.elementFromPoint(box.x+box.width/2,box.y+box.height/2);return {label:node.getAttribute('aria-label')||node.textContent.trim(),top:box.top,bottom:box.bottom,left:box.left,right:box.right,reachable:node.disabled||hit===node||node.contains(hit)};}));
    for(const button of pinned) {
        expect(button.top,button.label).toBeGreaterThanOrEqual(box.y-1);
        expect(button.bottom,button.label).toBeLessThanOrEqual(box.y+box.height+1);
        expect(button.left,button.label).toBeGreaterThanOrEqual(box.x-1);
        expect(button.right,button.label).toBeLessThanOrEqual(box.x+box.width+1);
        expect(button.reachable,button.label+' is unobscured').toBeTruthy();
    }
    const scrolling=await bodies.evaluateAll(nodes=>nodes.map(node=>{node.scrollTop=node.scrollHeight;return {height:node.clientHeight,reachesEnd:node.scrollTop+node.clientHeight>=node.scrollHeight-1};}));
    for(const body of scrolling) {expect(body.height).toBeGreaterThan(0);expect(body.reachesEnd).toBeTruthy();}
    const pickerChecks=[];
    for(let index=0;index<await fields.count();index++) pickerChecks.push(await assertDropdown(page,fields.nth(index)));
    await page.setViewportSize(viewport);
    await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    await active.evaluate(node=>{if(node?.isConnected && node!==document.body)node.focus({preventScroll:true});else document.activeElement?.blur();});
    await active.dispose();
    await bodies.evaluateAll((nodes,scroll)=>nodes.forEach((node,index)=>node.scrollTop=scroll[index]),scroll);
    await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    const layout=await inspectLayout(page);
    expect(layout,'Shared dialog badge and spacing geometry').toEqual([]);
    return {layout,width:viewport.width,height,pinned,scrolling,pickers:await fields.locator('.field-heading label').allTextContents(),pickerChecks};
}

export async function assertTextContrast(page) {
    const failures = await page.evaluate(() => {
        const rgb = value => (value.match(/[\d.]+/g) || []).map(Number);
        const luminance = values => values.slice(0,3).map(value=>{value/=255;return value<=0.04045?value/12.92:((value+0.055)/1.055)**2.4;}).reduce((sum,value,index)=>sum+value*[0.2126,0.7152,0.0722][index],0);
        const blend = (front,back) => front.slice(0,3).map((value,index)=>value*(front[3]??1)+back[index]*(1-(front[3]??1)));
        const failures=[];
        for (const element of document.querySelectorAll('body *')) {
            if (!(element instanceof HTMLElement) || !element.getClientRects().length || element.closest('[inert],[hidden],[disabled],[aria-disabled="true"],script,style') || ![...element.childNodes].some(node=>node.nodeType===Node.TEXT_NODE && node.textContent.trim())) continue;
            const style=getComputedStyle(element);
            if (style.visibility==='hidden' || style.opacity==='0') continue;
            const backgrounds=[];
            for (let parent=element;parent;parent=parent.parentElement) backgrounds.push(rgb(getComputedStyle(parent).backgroundColor));
            let background=rgb(getComputedStyle(document.body).getPropertyValue('--paper') || 'rgb(255,255,255)');
            if (background.length<3) background=[255,255,255];
            for (const color of backgrounds.reverse()) if(color.length>=3) background=blend(color,background);
            const foreground=blend(rgb(style.color),background);
            const ratio=(Math.max(luminance(foreground),luminance(background))+0.05)/(Math.min(luminance(foreground),luminance(background))+0.05);
            const large=parseFloat(style.fontSize)>=24 || (parseFloat(style.fontSize)>=18.66 && Number(style.fontWeight)>=700);
            if(ratio<(large?3:4.5)-0.01) failures.push({text:element.textContent.trim().slice(0,60),ratio:Math.round(ratio*100)/100,color:style.color,background});
        }
        return failures.slice(0,12);
    });
    expect(failures,'Visible text contrast against resolved CSS background colors').toEqual([]);
}

export async function confirmAction(page, trigger) {
    await trigger.click();
    const confirmation=page.getByRole('alertdialog');
    await expect(confirmation).toBeVisible();
    await expect(confirmation.locator('.confirmation-actions .secondary')).toBeFocused();
    await confirmation.locator('.confirmation-actions .primary').click();
    await expect(confirmation).not.toBeVisible();
}

export async function captureMotion(element, trigger, property) {
    await element.evaluate((node, property) => {
        node.__testedMotion = null;
        const record = event => {
            if (event.target !== node || event.propertyName !== property) return;
            node.removeEventListener('transitionrun', record);
            const animation = node.getAnimations().find(animation => animation.transitionProperty === property);
            if (!animation) return;
            animation.pause();
            const duration = animation.effect.getTiming().duration;
            const values = [0, duration / 2, duration].map(time => {
                animation.currentTime = time;
                const style = getComputedStyle(node);
                return property === 'opacity' ? Number(style.opacity) : new DOMMatrix(style.transform).m41;
            });
            node.__testedMotion = { duration, values };
            for (const animation of node.getAnimations()) animation.finish();
        };
        node.addEventListener('transitionrun', record);
    }, property);
    await trigger();
    await expect.poll(() => element.evaluate(node => node.__testedMotion)).not.toBeNull();
    return element.evaluate(node => node.__testedMotion);
}
