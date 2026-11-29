// jalaali-datepicker.js
class JalaaliDatePicker {
  constructor() {
    this.overlay = null;
    this.picker = null;
    this.currentInput = null;
    this.currentDate = this.today();
    this.viewMode = 'days'; // 'days', 'months', 'years'
    this.init();
  }

  init() {
    this.createPickerHTML();
    this.convertDateInputs();
    this.observeDOM();
  }

  observeDOM() {
    const observer = new MutationObserver(() => this.convertDateInputs());
    observer.observe(document.body, { childList: true, subtree: true });
  }

  convertDateInputs() {
    document.querySelectorAll('input[type="date"]').forEach(input => {
      if (!input.dataset.jalaaliConverted) {
        input.dataset.jalaaliConverted = 'true';
        
        const wrapper = document.createElement('div');
        wrapper.style.display = 'inline-block';
        wrapper.style.position = 'relative';
        
        const displayInput = document.createElement('input');
        displayInput.type = 'text';
        displayInput.placeholder = 'YYYY/MM/DD';
        displayInput.style.cssText = input.style.cssText;
        displayInput.className = input.className;
        displayInput.readOnly = true;
        displayInput.style.cursor = 'pointer';
        
        if (input.required) displayInput.required = true;
        
        input.type = 'hidden';
        input.name = input.name || input.id;
        
        input.parentNode.insertBefore(wrapper, input);
        wrapper.appendChild(displayInput);
        wrapper.appendChild(input);
        
        if (input.value) {
          const jalaali = this.gregorianToJalaali(input.value);
          displayInput.value = jalaali;
        }
        
        displayInput.addEventListener('click', () => this.show(input, displayInput));
      }
    });
  }

  createPickerHTML() {
    this.overlay = document.createElement('div');
    this.overlay.className = 'jdp-overlay';
    this.overlay.innerHTML = `
      <div class="jdp-picker">
        <div class="jdp-header">
          <button type="button" class="jdp-prev">‹</button>
          <div class="jdp-title"></div>
          <button type="button" class="jdp-next">›</button>
        </div>
        <div class="jdp-weekdays"></div>
        <div class="jdp-content"></div>
        <div class="jdp-footer">
          <button type="button" class="jdp-clear">پاک کردن</button>
        </div>
      </div>
    `;
    document.body.appendChild(this.overlay);
    this.picker = this.overlay.querySelector('.jdp-picker');

    this.overlay.addEventListener('click', (e) => {
      if (e.target === this.overlay) this.hide();
    });

    this.picker.querySelector('.jdp-prev').addEventListener('click', () => this.navigate(-1));
    this.picker.querySelector('.jdp-next').addEventListener('click', () => this.navigate(1));
    this.picker.querySelector('.jdp-title').addEventListener('click', () => this.switchViewMode());
    this.picker.querySelector('.jdp-clear').addEventListener('click', () => this.clearDate());

    this.addStyles();
  }

  addStyles() {
    if (document.getElementById('jdp-styles')) return;
    const style = document.createElement('style');
    style.id = 'jdp-styles';
    style.textContent = `
      .jdp-overlay {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(0,0,0,0.4);
        z-index: 9999;
        align-items: center;
        justify-content: center;
      }
      .jdp-overlay.active {
        display: flex;
      }
      .jdp-picker {
        background: #fff;
        border-radius: 8px;
        box-shadow: 0 4px 20px rgba(0,0,0,0.15);
        padding: 20px;
        min-width: 300px;
        font-family: system-ui, -apple-system, sans-serif;
      }
      .jdp-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 15px;
      }
      .jdp-header button {
        background: none;
        border: none;
        font-size: 24px;
        cursor: pointer;
        padding: 5px 10px;
        color: #333;
        transition: color 0.2s;
      }
      .jdp-header button:hover {
        color: #007bff;
      }
      .jdp-title {
        font-weight: 600;
        font-size: 16px;
        color: #333;
        cursor: pointer;
        padding: 5px 10px;
        border-radius: 4px;
        transition: background 0.2s;
      }
      .jdp-title:hover {
        background: #f0f0f0;
      }
      .jdp-weekdays {
        display: grid;
        grid-template-columns: repeat(7, 1fr);
        gap: 5px;
        margin-bottom: 10px;
      }
      .jdp-weekdays div {
        text-align: center;
        font-size: 13px;
        font-weight: 600;
        color: #666;
        padding: 8px 0;
      }
      .jdp-content {
        display: grid;
        grid-template-columns: repeat(7, 1fr);
        gap: 5px;
      }
      .jdp-content.months-view,
      .jdp-content.years-view {
        grid-template-columns: repeat(3, 1fr);
      }
      .jdp-content button {
        aspect-ratio: 1;
        border: none;
        background: none;
        cursor: pointer;
        border-radius: 6px;
        font-size: 14px;
        transition: all 0.2s;
        color: #333;
      }
      .jdp-content.months-view button,
      .jdp-content.years-view button {
        aspect-ratio: auto;
        padding: 12px 8px;
      }
      .jdp-content button:hover:not(:disabled) {
        background: #e3f2fd;
      }
      .jdp-content button:disabled {
        color: #ccc;
        cursor: default;
      }
      .jdp-content button.today {
        font-weight: 700;
        color: #007bff;
      }
      .jdp-content button.selected {
        background: #007bff;
        color: #fff;
      }
      .jdp-footer {
        margin-top: 15px;
        padding-top: 15px;
        border-top: 1px solid #e0e0e0;
        text-align: center;
      }
      .jdp-clear {
        background: #f44336;
        color: #fff;
        border: none;
        padding: 8px 20px;
        border-radius: 6px;
        cursor: pointer;
        font-size: 14px;
        transition: background 0.2s;
      }
      .jdp-clear:hover {
        background: #d32f2f;
      }
    `;
    document.head.appendChild(style);
  }

  show(hiddenInput, displayInput) {
    this.currentInput = hiddenInput;
    this.displayInput = displayInput;
    this.viewMode = 'days';
    
    if (hiddenInput.value) {
      const [y, m, d] = this.gregorianToJalaaliArray(hiddenInput.value);
      this.currentDate = { y, m, d };
    } else {
      this.currentDate = this.today();
    }
    
    this.render();
    this.overlay.classList.add('active');
  }

  hide() {
    this.overlay.classList.remove('active');
    this.currentInput = null;
    this.displayInput = null;
  }

  clearDate() {
    this.currentInput.value = '';
    this.displayInput.value = '';
    this.hide();
  }

  switchViewMode() {
    if (this.viewMode === 'days') {
      this.viewMode = 'months';
    } else if (this.viewMode === 'months') {
      this.viewMode = 'years';
    }
    this.render();
  }

  navigate(delta) {
    if (this.viewMode === 'days') {
      this.currentDate.m += delta;
      if (this.currentDate.m > 12) {
        this.currentDate.m = 1;
        this.currentDate.y++;
      } else if (this.currentDate.m < 1) {
        this.currentDate.m = 12;
        this.currentDate.y--;
      }
    } else if (this.viewMode === 'months') {
      this.currentDate.y += delta;
    } else if (this.viewMode === 'years') {
      this.currentDate.y += delta * 12;
    }
    this.render();
  }

  render() {
    if (this.viewMode === 'days') {
      this.renderDays();
    } else if (this.viewMode === 'months') {
      this.renderMonths();
    } else if (this.viewMode === 'years') {
      this.renderYears();
    }
  }

  renderDays() {
    const monthNames = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
    const weekdays = ['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج'];
    
    this.picker.querySelector('.jdp-title').textContent = `${monthNames[this.currentDate.m - 1]} ${this.currentDate.y}`;
    
    const weekdaysHTML = weekdays.map(w => `<div>${w}</div>`).join('');
    this.picker.querySelector('.jdp-weekdays').innerHTML = weekdaysHTML;
    this.picker.querySelector('.jdp-weekdays').style.display = 'grid';

    const content = this.picker.querySelector('.jdp-content');
    content.className = 'jdp-content';

    const daysInMonth = this.jalaaliMonthLength(this.currentDate.y, this.currentDate.m);
    const firstDayOfWeek = this.jalaaliToDateObject(this.currentDate.y, this.currentDate.m, 1).getDay();
    const offset = (firstDayOfWeek + 1) % 7;

    let daysHTML = '';
    for (let i = 0; i < offset; i++) {
      daysHTML += '<button type="button" disabled></button>';
    }

    const today = this.today();
    const selectedDay = this.currentInput?.value ? 
      this.gregorianToJalaaliArray(this.currentInput.value)[2] : null;

    for (let day = 1; day <= daysInMonth; day++) {
      const isToday = today.y === this.currentDate.y && today.m === this.currentDate.m && today.d === day;
      const isSelected = selectedDay === day && 
        this.currentInput?.value && 
        this.gregorianToJalaaliArray(this.currentInput.value)[0] === this.currentDate.y &&
        this.gregorianToJalaaliArray(this.currentInput.value)[1] === this.currentDate.m;
      
      daysHTML += `<button type="button" class="${isToday ? 'today' : ''} ${isSelected ? 'selected' : ''}" data-day="${day}">${day}</button>`;
    }

    content.innerHTML = daysHTML;

    content.querySelectorAll('button:not(:disabled)').forEach(btn => {
      btn.addEventListener('click', () => this.selectDate(parseInt(btn.dataset.day)));
    });
  }

  renderMonths() {
    const monthNames = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
    
    this.picker.querySelector('.jdp-title').textContent = `${this.currentDate.y}`;
    this.picker.querySelector('.jdp-weekdays').style.display = 'none';

    const content = this.picker.querySelector('.jdp-content');
    content.className = 'jdp-content months-view';

    const today = this.today();
    const selectedMonth = this.currentInput?.value ? 
      this.gregorianToJalaaliArray(this.currentInput.value)[1] : null;

    let monthsHTML = '';
    for (let m = 1; m <= 12; m++) {
      const isToday = today.y === this.currentDate.y && today.m === m;
      const isSelected = selectedMonth === m && 
        this.currentInput?.value && 
        this.gregorianToJalaaliArray(this.currentInput.value)[0] === this.currentDate.y;
      
      monthsHTML += `<button type="button" class="${isToday ? 'today' : ''} ${isSelected ? 'selected' : ''}" data-month="${m}">${monthNames[m - 1]}</button>`;
    }

    content.innerHTML = monthsHTML;

    content.querySelectorAll('button').forEach(btn => {
      btn.addEventListener('click', () => {
        this.currentDate.m = parseInt(btn.dataset.month);
        this.viewMode = 'days';
        this.render();
      });
    });
  }

  renderYears() {
    const startYear = Math.floor(this.currentDate.y / 12) * 12;
    
    this.picker.querySelector('.jdp-title').textContent = `${startYear} - ${startYear + 11}`;
    this.picker.querySelector('.jdp-weekdays').style.display = 'none';

    const content = this.picker.querySelector('.jdp-content');
    content.className = 'jdp-content years-view';

    const today = this.today();
    const selectedYear = this.currentInput?.value ? 
      this.gregorianToJalaaliArray(this.currentInput.value)[0] : null;

    let yearsHTML = '';
    for (let y = startYear; y < startYear + 12; y++) {
      const isToday = today.y === y;
      const isSelected = selectedYear === y;
      
      yearsHTML += `<button type="button" class="${isToday ? 'today' : ''} ${isSelected ? 'selected' : ''}" data-year="${y}">${y}</button>`;
    }

    content.innerHTML = yearsHTML;

    content.querySelectorAll('button').forEach(btn => {
      btn.addEventListener('click', () => {
        this.currentDate.y = parseInt(btn.dataset.year);
        this.viewMode = 'months';
        this.render();
      });
    });
  }

selectDate(day) {
  const gregorian = this.jalaaliToGregorian(this.currentDate.y, this.currentDate.m, day);
  const jalaali = `${this.currentDate.y}/${String(this.currentDate.m).padStart(2, '0')}/${String(day).padStart(2, '0')}`;
  
  this.currentInput.value = gregorian;
  this.displayInput.value = jalaali;
  
  // Trigger change event
  this.currentInput.dispatchEvent(new Event('change', { bubbles: true }));
  
  this.hide();
}


  today() {
    const now = new Date();
    return this.gregorianToJalaaliObject(now.getFullYear(), now.getMonth() + 1, now.getDate());
  }

  jalaaliToGregorian(jy, jm, jd) {
    let gy;
    if (jy > 979) {
      gy = 1600;
      jy -= 979;
    } else {
      gy = 621;
    }

    let days = 365 * jy +
      Math.floor(jy / 33) * 8 +
      Math.floor(((jy % 33) + 3) / 4) +
      78 +
      jd +
      (jm < 7 ? (jm - 1) * 31 : (jm - 7) * 30 + 186);

    gy += 400 * Math.floor(days / 146097);
    days %= 146097;

    if (days > 36524) {
      gy += 100 * Math.floor(--days / 36524);
      days %= 36524;
      if (days >= 365) days++;
    }

    gy += 4 * Math.floor(days / 1461);
    days %= 1461;

    if (days > 365) {
      gy += Math.floor((days - 1) / 365);
      days = (days - 1) % 365;
    }

    let gd = days + 1;
    const sal_a = [0,31,((gy % 4 === 0 && gy % 100 !== 0) || (gy % 400 === 0)) ? 29 : 28,31,30,31,30,31,31,30,31,30,31];
    let gm;
    for (gm = 1; gm <= 12 && gd > sal_a[gm]; gm++) {
      gd -= sal_a[gm];
    }

    return `${gy}-${String(gm).padStart(2, '0')}-${String(gd).padStart(2, '0')}`;
  }

  gregorianToJalaali(gregorian) {
    const [y, m, d] = gregorian.split('-').map(Number);
    const j = this.gregorianToJalaaliObject(y, m, d);
    return `${j.y}/${String(j.m).padStart(2, '0')}/${String(j.d).padStart(2, '0')}`;
  }

  gregorianToJalaaliArray(gregorian) {
    const [y, m, d] = gregorian.split('-').map(Number);
    const j = this.gregorianToJalaaliObject(y, m, d);
    return [j.y, j.m, j.d];
  }

  jalaaliToDateObject(jy, jm, jd) {
    const g = this.jalaaliToGregorianParts(jy, jm, jd);
    return new Date(g.y, g.m - 1, g.d);
  }

  jalaaliToGregorianParts(jy, jm, jd) {
    let gy;
    if (jy > 979) {
      gy = 1600;
      jy -= 979;
    } else {
      gy = 621;
    }

    let days = 365 * jy +
      Math.floor(jy / 33) * 8 +
      Math.floor(((jy % 33) + 3) / 4) +
      78 +
      jd +
      (jm < 7 ? (jm - 1) * 31 : (jm - 7) * 30 + 186);

    gy += 400 * Math.floor(days / 146097);
    days %= 146097;

    if (days > 36524) {
      gy += 100 * Math.floor(--days / 36524);
      days %= 36524;
      if (days >= 365) days++;
    }

    gy += 4 * Math.floor(days / 1461);
    days %= 1461;

    if (days > 365) {
      gy += Math.floor((days - 1) / 365);
      days = (days - 1) % 365;
    }

    let gd = days + 1;
    const sal_a = [0,31,((gy % 4 === 0 && gy % 100 !== 0) || (gy % 400 === 0)) ? 29 : 28,31,30,31,30,31,31,30,31,30,31];
    let gm;
    for (gm = 1; gm <= 12 && gd > sal_a[gm]; gm++) {
      gd -= sal_a[gm];
    }

    return { y: gy, m: gm, d: gd };
  }

  gregorianToJalaaliObject(gy, gm, gd) {
    const g_d_m = [0,31,59,90,120,151,181,212,243,273,304,334];
    let jy;
    if (gy > 1600) {
      jy = 979;
      gy -= 1600;
    } else {
      jy = 0;
      gy -= 621;
    }

    const gy2 = gm > 2 ? gy + 1 : gy;
    let days = 365 * gy +
      Math.floor((gy2 + 3) / 4) -
      Math.floor((gy2 + 99) / 100) +
      Math.floor((gy2 + 399) / 400) -
      80 +
      gd +
      g_d_m[gm - 1];

    jy += 33 * Math.floor(days / 12053);
    days %= 12053;

    jy += 4 * Math.floor(days / 1461);
    days %= 1461;

    if (days > 365) {
      jy += Math.floor((days - 1) / 365);
      days = (days - 1) % 365;
    }

    const jm = days < 186 ? 1 + Math.floor(days / 31) : 7 + Math.floor((days - 186) / 30);
    const jd = 1 + (days < 186 ? days % 31 : (days - 186) % 30);

    return { y: jy, m: jm, d: jd };
  }

  jalaaliToJdn(jy, jm, jd) {
    const epbase = jy - (jy >= 0 ? 474 : 473);
    const epyear = 474 + (epbase % 2820);
    return jd + (jm <= 7 ? (jm - 1) * 31 : (jm - 1) * 30 + 6) +
      Math.floor((epyear * 682 - 110) / 2816) +
      (epyear - 1) * 365 + Math.floor(epbase / 2820) * 1029983 + 1948320;
  }

  jdnToJalaali(jdn) {
    const depoch = jdn - this.jalaaliToJdn(475, 1, 1);
    const cycle = Math.floor(depoch / 1029983);
    const cyear = depoch % 1029983;
    let ycycle = cyear === 1029982 ? 2820 : Math.floor((cyear * 2816 + 1031337) / 1028522);
    const jy = ycycle + 2820 * cycle + 474;
    const aux = this.jalaaliToJdn(jy, 1, 1);
    let jm = Math.ceil((jdn - aux + 1) / 30.6);
    if (jm > 12) jm = 12;
    const jd = jdn - this.jalaaliToJdn(jy, jm, 1) + 1;
    return [jy >= 1 ? jy : jy - 1, jm, jd];
  }

  gregorianToJdn(gy, gm, gd) {
    return Math.floor((1461 * (gy + 4800 + Math.floor((gm - 14) / 12))) / 4) +
      Math.floor((367 * (gm - 2 - 12 * Math.floor((gm - 14) / 12))) / 12) -
      Math.floor((3 * Math.floor((gy + 4900 + Math.floor((gm - 14) / 12)) / 100)) / 4) +
      gd - 32075;
  }

  jdnToGregorian(jdn) {
    const a = jdn + 32044;
    const b = Math.floor((4 * a + 3) / 146097);
    const c = a - Math.floor((146097 * b) / 4);
    const d = Math.floor((4 * c + 3) / 1461);
    const e = c - Math.floor((1461 * d) / 4);
    const m = Math.floor((5 * e + 2) / 153);
    const gd = e - Math.floor((153 * m + 2) / 5) + 1;
    const gm = m + 3 - 12 * Math.floor(m / 10);
    const gy = 100 * b + d - 4800 + Math.floor(m / 10);
    return [gy, gm, gd];
  }

  jalaaliMonthLength(jy, jm) {
    if (jm <= 6) return 31;
    if (jm <= 11) return 30;
    return this.isLeapJalaaliYear(jy) ? 30 : 29;
  }

  isLeapJalaaliYear(jy) {
    const mod = jy > 0 ? jy - 474 : jy - 473;
    const cycle = ((mod % 2820) + 2820) % 2820 + 474;
    return ((cycle + 38) * 682) % 2816 < 682;
  }
}

document.addEventListener('DOMContentLoaded', () => new JalaaliDatePicker());
document.addEventListener('DOMContentLoaded', () => { window._jdp = new JalaaliDatePicker(); });
