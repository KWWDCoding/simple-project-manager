const CalendarView = {
  currentMonth: new Date().getMonth(),
  currentYear: new Date().getFullYear(),
  sortables: [],
  sidebarOpen: localStorage.getItem('calendar-sidebar-open') !== 'false',

  render(projects, filters) {
    this._loadView();

    const container = document.getElementById('calendar-view');
    this.destroy();

    const monthNames = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    const dayNames = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];

    const firstDay = new Date(this.currentYear, this.currentMonth, 1);
    const daysInMonth = new Date(this.currentYear, this.currentMonth + 1, 0).getDate();
    const startDay = (firstDay.getDay() + 6) % 7; // Monday=0

    const today = new Date();
    const todayStr = `${today.getFullYear()}-${String(today.getMonth()+1).padStart(2,'0')}-${String(today.getDate()).padStart(2,'0')}`;

    // Unscheduled projects and parts (exclude Idea status)
    const ideaStatus = APP.statuses.find(s => s.slug === 'idea');
    const notIdea = p => !ideaStatus || p.status_id != ideaStatus.id;
    const unscheduled = projects.filter(p => !p.planned_publish_date && notIdea(p) && (!p.parts || !p.parts.length));
    const unscheduledParts = [];
    for (const p of projects) {
      if (p.parts) {
        p.parts.forEach((part, idx) => {
          if (notIdea(p) && !part.planned_publish_date) {
            unscheduledParts.push({ type: 'part', data: part, parent: p, partIndex: idx + 1, totalParts: p.parts.length });
          }
        });
      }
    }
    const totalUnscheduled = unscheduled.length + unscheduledParts.length;

    let html = `
      <div class="calendar-header">
        <div class="calendar-header-left">
          <span class="sidebar-toggle tooltip" id="sidebar-toggle">
            &#9776;<span class="tooltiptext">Toggle<br>Sidebar</span>
            ${totalUnscheduled > 0 ? `<span class="sidebar-badge">${totalUnscheduled > 99 ? '99+' : totalUnscheduled}</span>` : ''}
          </span>
          <h2>${monthNames[this.currentMonth]} ${this.currentYear}</h2>
        </div>
        <div class="calendar-nav">
          <button id="cal-prev">&larr;</button>
          <button id="cal-today">Today</button>
          <button id="cal-next">&rarr;</button>
        </div>
      </div>`;

    html += `<div class="calendar-body">
      <div class="calendar-sidebar${this.sidebarOpen ? '' : ' collapsed'}" id="calendar-sidebar">
        <h3>Unscheduled${totalUnscheduled ? ` (${totalUnscheduled})` : ''}</h3>
        <div class="unscheduled-list" data-date="">
          ${totalUnscheduled ? unscheduled.map(p => this.projectHtml(p)).join('') + unscheduledParts.map(item => this.partHtml(item)).join('') : '<p style="color:var(--text-secondary);font-size:12px;">No unscheduled items</p>'}
          <div class="unscheduled-dropzone" data-date="">Unschedule</div>
        </div>
      </div>
      <div class="calendar-grid">`;

    // Day headers
    for (const d of dayNames) {
      html += `<div class="calendar-day-header">${d}</div>`;
    }

    // Build map of items by date (projects + parts)
    const itemMap = {};
    for (const p of projects) {
      if (p.planned_publish_date) {
        if (!itemMap[p.planned_publish_date]) itemMap[p.planned_publish_date] = [];
        itemMap[p.planned_publish_date].push({ type: 'project', data: p });
      }
      if (p.parts) {
        p.parts.forEach((part, idx) => {
          if (part.planned_publish_date) {
            if (!itemMap[part.planned_publish_date]) itemMap[part.planned_publish_date] = [];
            itemMap[part.planned_publish_date].push({ type: 'part', data: part, parent: p, partIndex: idx + 1, totalParts: p.parts.length });
          }
        });
      }
    }

    // Leading days from previous month
    const prevMonth = this.currentMonth === 0 ? 11 : this.currentMonth - 1;
    const prevYear = this.currentMonth === 0 ? this.currentYear - 1 : this.currentYear;
    const prevMonthLastDay = new Date(prevYear, prevMonth + 1, 0).getDate();
    for (let i = 0; i < startDay; i++) {
      const dayNum = prevMonthLastDay - startDay + i + 1;
      const dateStr = `${prevYear}-${String(prevMonth+1).padStart(2,'0')}-${String(dayNum).padStart(2,'0')}`;
      const isToday = dateStr === todayStr;
      const dayItems = itemMap[dateStr] || [];
      html += `<div class="calendar-day other-month${isToday ? ' today' : ''}" data-date="${dateStr}">
        <div class="day-number">${dayNum}</div>
        <div class="day-projects" data-date="${dateStr}">
          ${dayItems.map(item => item.type === 'project' ? this.projectHtml(item.data) : this.partHtml(item)).join('')}
        </div>
      </div>`;
    }

    // Days
    for (let d = 1; d <= daysInMonth; d++) {
      const dateStr = `${this.currentYear}-${String(this.currentMonth+1).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
      const isToday = dateStr === todayStr;
      const dayItems = itemMap[dateStr] || [];

      html += `<div class="calendar-day ${isToday ? 'today' : ''}" data-date="${dateStr}">
        <div class="day-number">${d}</div>
        <div class="day-projects" data-date="${dateStr}">
          ${dayItems.map(item => item.type === 'project' ? this.projectHtml(item.data) : this.partHtml(item)).join('')}
        </div>
      </div>`;
    }

    // Trailing days from next month
    const totalCells = startDay + daysInMonth;
    const totalSlots = Math.ceil(totalCells / 7) * 7;
    const nextMonth = this.currentMonth === 11 ? 0 : this.currentMonth + 1;
    const nextYear = this.currentMonth === 11 ? this.currentYear + 1 : this.currentYear;
    for (let i = totalCells; i < totalSlots; i++) {
      const dayNum = i - totalCells + 1;
      const dateStr = `${nextYear}-${String(nextMonth+1).padStart(2,'0')}-${String(dayNum).padStart(2,'0')}`;
      const isToday = dateStr === todayStr;
      const dayItems = itemMap[dateStr] || [];
      html += `<div class="calendar-day other-month${isToday ? ' today' : ''}" data-date="${dateStr}">
        <div class="day-number">${dayNum}</div>
        <div class="day-projects" data-date="${dateStr}">
          ${dayItems.map(item => item.type === 'project' ? this.projectHtml(item.data) : this.partHtml(item)).join('')}
        </div>
      </div>`;
    }

    html += '</div>'; // close calendar-grid
    html += '</div>'; // close calendar-body

    container.innerHTML = html;

    // Click handlers for part action buttons
    container.addEventListener('click', (e) => {
      const btn = e.target.closest('.part-action-btn');
      if (!btn) return;
      const projectId = parseInt(btn.dataset.projectId);
      if (btn.dataset.action === 'edit') {
        APP.openProject(projectId);
      } else if (btn.dataset.action === 'parts') {
        APP.openPartsModal(projectId);
      }
    });

    // Navigation
    document.getElementById('cal-prev')?.addEventListener('click', () => {
      this.currentMonth--;
      if (this.currentMonth < 0) { this.currentMonth = 11; this.currentYear--; }
      this._saveView();
      APP.refreshCalendar();
    });
    document.getElementById('cal-next')?.addEventListener('click', () => {
      this.currentMonth++;
      if (this.currentMonth > 11) { this.currentMonth = 0; this.currentYear++; }
      this._saveView();
      APP.refreshCalendar();
    });
    document.getElementById('cal-today')?.addEventListener('click', () => {
      this.currentMonth = today.getMonth();
      this.currentYear = today.getFullYear();
      this._saveView();
      APP.refreshCalendar();
    });

    // Sidebar toggle
    document.getElementById('sidebar-toggle')?.addEventListener('click', () => {
      this.sidebarOpen = !this.sidebarOpen;
      localStorage.setItem('calendar-sidebar-open', this.sidebarOpen);
      document.getElementById('calendar-sidebar').classList.toggle('collapsed');
    });

    this.initSortable();
  },

  _loadView() {
    try {
      const saved = JSON.parse(localStorage.getItem('calendar-view-month'));
      if (saved && typeof saved.month === 'number' && typeof saved.year === 'number') {
        this.currentMonth = saved.month;
        this.currentYear = saved.year;
      }
    } catch (e) {}
  },

  _saveView() {
    localStorage.setItem('calendar-view-month', JSON.stringify({ month: this.currentMonth, year: this.currentYear }));
  },

  removeProject(projectId) {
    document.querySelectorAll('#calendar-view [data-project-id="' + projectId + '"]').forEach(el => el.remove());
    this._updateUnscheduled();
  },

  _updateUnscheduled() {
    const ideaStatus = APP.statuses.find(s => s.slug === 'idea');
    const notIdea = p => !ideaStatus || p.status_id != ideaStatus.id;
    let count = APP.projects.filter(p => !p.planned_publish_date && notIdea(p) && (!p.parts || !p.parts.length)).length;
    for (const p of APP.projects) {
      if (p.parts) {
        p.parts.forEach(part => {
          if (notIdea(p) && !part.planned_publish_date) count++;
        });
      }
    }
    const sidebar = document.getElementById('calendar-sidebar');
    if (!sidebar) return;
    const heading = sidebar.querySelector('h3');
    if (heading) heading.textContent = 'Unscheduled' + (count ? ' (' + count + ')' : '');
    const badge = document.getElementById('sidebar-badge');
    if (badge) {
      if (count > 0) badge.textContent = count > 99 ? '99+' : count;
      else badge.remove();
    }
    const list = sidebar.querySelector('.unscheduled-list');
    if (!list) return;
    const placeholder = list.querySelector('p');
    if (count === 0) {
      if (!placeholder) {
        const p = document.createElement('p');
        p.style.color = 'var(--text-secondary)';
        p.style.fontSize = '12px';
        p.textContent = 'No unscheduled items';
        const dropzone = list.querySelector('.unscheduled-dropzone');
        list.insertBefore(p, dropzone);
      }
    } else if (placeholder) {
      placeholder.remove();
    }
  },

  projectHtml(p) {
    const companyColor = p.company_color || '#32cd32';
    const completed = APP.isProjectCompleted(p);
    const actions = APP.canEdit ? `<span class="project-actions">
        <span class="tooltip">
          <img src="public/img/edit.png" class="part-action-btn icon-img" data-action="edit" data-project-id="${p.id}" alt="Edit">
          <span class="tooltiptext">Edit ${t('project_singular')}</span>
        </span>
        <span class="tooltip">
          <img src="public/img/${p.parts && p.parts.length > 0 ? 'has-parts' : 'parts'}.png" class="part-action-btn icon-img" data-action="parts" data-project-id="${p.id}" alt="${t('part_plural')}">
          <span class="tooltiptext">Edit ${t('part_plural')}</span>
        </span>
      </span>` : '';
    return `<div class="day-project${completed ? ' completed' : ''}" data-project-id="${p.id}" style="--company-color:${companyColor}" draggable="false">
      <span class="project-label">${this.esc(p.title)}${completed ? ` <span class="complete-badge">${t('project_complete')}</span>` : ''}${p.sponsor_name ? ` <span class="sponsor-badge" title="${p.sponsor_type_name || 'Sponsor'}">${this.esc(p.sponsor_name)}</span>` : ''}</span>
      ${actions}
    </div>`;
  },

  partHtml(item) {
    const p = item.parent;
    const companyColor = p.company_color || '#32cd32';
    const partCompleted = item.data.planned_publish_date && APP.isDatePassed(item.data.planned_publish_date);
    const actions = APP.canEdit ? `<span class="part-actions">
        <span class="part-counter">${item.partIndex}/${item.totalParts}</span>
        <span class="tooltip">
          <img src="public/img/edit.png" class="part-action-btn icon-img" data-action="edit" data-project-id="${p.id}" alt="Edit">
          <span class="tooltiptext">Edit ${t('project_singular')}</span>
        </span>
        <span class="tooltip">
          <img src="public/img/has-parts.png" class="part-action-btn icon-img" data-action="parts" data-project-id="${p.id}" alt="${t('part_plural')}">
          <span class="tooltiptext">Edit ${t('part_plural')}</span>
        </span>
      </span>` : '';
    return `<div class="day-project day-part${partCompleted ? ' completed' : ''}" data-part-id="${item.data.id}" data-project-id="${p.id}" style="--company-color:${companyColor}" draggable="false">
      <span class="part-label">${this.esc(p.title)} — ${this.esc(item.data.title)}</span>
      ${actions}
    </div>`;
  },

  initSortable() {
    if (!APP.canEdit) return;
    this._refreshing = false;
    document.querySelectorAll('.day-projects').forEach(el => {
      const sortable = Sortable.create(el, {
        group: 'calendar',
        filter: '.part-action-btn',
        preventOnFilter: false,
        animation: 150,
        ghostClass: 'sortable-ghost',
        forceFallback: true,
        onEnd: async (evt) => {
          const partId = evt.item.dataset.partId;
          const projectId = evt.item.dataset.projectId;
          const newDate = evt.to.dataset.date || null;
          try {
            if (partId) {
              await API.updateProjectPart(parseInt(partId), { planned_publish_date: newDate });
            } else if (projectId) {
              await API.updateProject(parseInt(projectId), { planned_publish_date: newDate });
            }
            APP.toast('Publication date updated', 'success');
            if (!this._refreshing) { this._refreshing = true; APP.refresh(); }
          } catch (e) {
            APP.toast('Failed to update date: ' + e.message, 'error');
            if (!this._refreshing) { this._refreshing = true; APP.refresh(); }
          }
        },
      });
      this.sortables.push(sortable);
    });

    // Unscheduled list
    const unsched = document.querySelector('.unscheduled-list');
    if (unsched) {
      const sortable = Sortable.create(unsched, {
        group: 'calendar',
        filter: '.part-action-btn',
        preventOnFilter: false,
        animation: 150,
        ghostClass: 'sortable-ghost',
        forceFallback: true,
        onEnd: async (evt) => {
          const partId = evt.item.dataset.partId;
          const projectId = evt.item.dataset.projectId;
          const newDate = evt.to.dataset.date || null;
          if (evt.from !== evt.to || newDate !== '') {
            try {
              if (partId) {
                await API.updateProjectPart(parseInt(partId), { planned_publish_date: newDate });
              } else if (projectId) {
                await API.updateProject(parseInt(projectId), { planned_publish_date: newDate });
              }
              APP.toast('Publication date updated', 'success');
              if (!this._refreshing) { this._refreshing = true; APP.refresh(); }
            } catch (e) {
              APP.toast('Failed to update date: ' + e.message, 'error');
              if (!this._refreshing) { this._refreshing = true; APP.refresh(); }
            }
          }
        },
      });
      this.sortables.push(sortable);
    }
  },

  destroy() {
    this.sortables.forEach(s => s.destroy());
    this.sortables = [];
  },

  esc(str) {
    if (!str) return '';
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  },
};
