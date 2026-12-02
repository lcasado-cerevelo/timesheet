const { record } = require('./lib');
const shots = process.argv.includes('--shots'); const only = process.argv.find(a => /^\d$/.test(a));
const P = process.env.DEMO_PASSWORD;
const SEGS = {
  0: ['0-intro', null, async h => {}],
  1: ['1-consultor', 'ricardo.cruz@demo.cerevelo.com', async h => {
    await h.scene('hoja');
    await h.click(h.page.locator('.wkrow').first().locator('input.wkc').nth(1)); await h.scene('dia');
    await h.page.keyboard.press('Escape'); await h.hold(400);
    await h.scrollTo(380); await h.scene('enviar');
    await h.scrollTo(0);
    await h.click('.subtabs a[href="#/weeks"]'); await h.scene('semanas');
    await h.nav('mycommissions'); await h.scene('comisiones', async () => { await h.hold(3500); await h.scrollTo(260); });
    await h.nav('invoices'); await h.scene('facturas');
    await h.scrollTo(420); await h.scene('historial');
    await h.nav('reports'); await h.scene('reporte');
  }],
  2: ['2-empleado', 'ana.torres@demo.cerevelo.com', async h => {
    await h.scene('hoja');
    await h.scene('codigo', async () => { await h.moveTo(h.page.locator('.wkrow select').nth(2)); });
    await h.scrollTo(380); await h.scene('total');
    await h.scrollTo(0);
    await h.click('.subtabs a[href="#/weeks"]'); await h.scene('semanas');
    await h.nav('mycommissions'); await h.scene('comisiones');
  }],
  3: ['3-aprobador-interno', 'patricia.colon@demo.cerevelo.com', async h => {
    await h.nav('approvals'); await h.scene('pendientes');
    await h.click(h.page.locator('.rvrow .rowbtn').first()); await h.scene('detalle');
    await h.scene('firmas', async () => { await h.hold(1500); await h.click('.rvapp > summary'); });
    await h.scrollToEl('#ap-comment', 300); await h.scene('decidir', async () => { await h.moveTo('#ap-comment'); });
    await h.scene('aprobada', async () => { await h.type('[data-sig]', P); await h.click('[data-act=int-approve]'); });
    await h.scrollTo(0); await h.hold(600);
    await h.click('[data-act=rv-status][data-s=approved]'); await h.scene('historial');
    await h.nav('tasks'); await h.scene('tareas');
  }],
  4: ['4-aprobador-externo', 'nelson.baez@demo.cerevelo.com', async h => {
    await h.scene('pendientes');
    await h.click(h.page.locator('.rvrow .rowbtn').first()); await h.scene('detalle');
    await h.scrollTo(0);
    await h.click('[data-act=rv-all]'); await h.scene('varias');
    await h.scene('clave', async () => { await h.type('[data-sig]', P); });
    await h.click('[data-act=rv-approve-many]'); await h.scene('aprobadas');
    await h.click('[data-act=rv-status][data-s=approved]'); await h.scene('historial');
  }],
  5: ['5-gerente-de-proyecto', 'elena.robles@demo.cerevelo.com', async h => {
    await h.nav('progress'); await h.scene('avance');
    await h.scrollTo(450); await h.scene('tareas');
    await h.scrollTo(0);
    await h.nav('reports'); await h.scene('reporte');
    await h.page.selectOption('select[name=group]', 'person'); await h.click('form[data-form=report] button[type=submit]'); await h.scene('persona');
    await h.click('.subtabs a[href="#/clientsheet"]'); await h.scene('hoja');
    await h.click('form[data-form=cs] button[type=submit]'); await h.scrollTo(380); await h.scene('previa');
  }],
  6: ['6-oficina', 'oficina@demo.cerevelo.com', async h => {
    await h.nav('approvals'); await h.scene('aprobaciones');
    await h.click('[data-act=rv-status][data-s=progress]'); await h.scene('curso');
    await h.nav('progress'); await h.scene('avance');
    await h.nav('commissions'); await h.scene('comisiones');
    await h.nav('invoices'); await h.scrollTo(300); await h.scene('facturas');
    await h.scrollTo(0);
    await h.nav('reports'); await h.scene('reporte');
    await h.click('.subtabs a[href="#/export"]'); await h.scene('exportar');
  }],
  7: ['7-dueno', 'dueno@demo.cerevelo.com', async h => {
    await h.nav('people'); await h.scene('personas');
    await h.click(h.page.locator('.rw', { hasText: 'Ricardo Cruz' }).locator('[data-act=pp-edit]')); await h.scene('persona');
    await h.page.keyboard.press('Escape'); await h.hold(500);
    await h.scrollTo(700); await h.scene('cobro');
    await h.scrollTo(0);
    await h.click('.subtabs a[href="#/approvers"]'); await h.scene('aprobadores');
    await h.click('.subtabs a[href="#/customers"]'); await h.scene('clientes');
    await h.click('.subtabs a[href="#/projects"]'); await h.scene('proyectos');
    await h.click(h.page.getByRole('button', { name: /^(Editar|Edit)$/ }).first()); await h.scene('proyecto');
    await h.page.evaluate(() => { const box = [...document.querySelectorAll('*')].find(el => el.querySelector('input[name=code]') && el.scrollHeight > el.clientHeight + 60 && /auto|scroll/.test(getComputedStyle(el).overflowY)); if (box) box.scrollTo({ top: 1000, behavior: 'smooth' }); }); await h.hold(900); await h.scene('servicios');
    await h.page.keyboard.press('Escape'); await h.hold(500);
    await h.nav('tasks'); await h.scene('completar');
    await h.click('.subtabs a[href="#/commissions"]'); await h.scene('liberar');
    await h.nav('rules'); await h.scene('reglas', async () => { await h.hold(3000); await h.scrollTo(420); });
    await h.click('.subtabs a[href="#/brand"]'); await h.scene('marca');
    await h.click('.subtabs a[href="#/integrations"]'); await h.scene('integracion');
  }],
  8: ['8-cierre', null, async h => {}],
};
(async () => { for (const k of Object.keys(SEGS)) { if (only && only !== k) continue; const [name, email, run] = SEGS[k]; await record(name, email, run, { shots }); } })();
