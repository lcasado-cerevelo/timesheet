const { record } = require('./lib');
const shots = process.argv.includes('--shots');
record('1-consultor', 'ricardo.cruz@demo.cerevelo.com', async h => {
  await h.scene('hoja de la semana', 3500);
  await h.scrollTo(260); await h.scene('lineas y horas', 3000);
  await h.scrollTo(700); await h.scene('totales y enviar', 3000);
  await h.scrollTo(0);
  await h.click('.subtabs a[href="#/weeks"]'); await h.scene('todas las semanas', 3500);
  await h.nav('mycommissions'); await h.scene('mis comisiones', 4000);
  await h.nav('invoices'); await h.scene('facturas', 4000);
  await h.scrollTo(500); await h.scene('historial de facturas', 3000);
  await h.nav('reports'); await h.scene('reportes', 3500);
}, { shots });
