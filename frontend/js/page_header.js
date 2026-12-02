(function () {
  const HEADER_SELECTOR = 'header.page-header';

  function createTextElement(tagName, className, text) {
    if (!text) {
      return null;
    }
    const element = document.createElement(tagName);
    element.className = className;
    element.textContent = text;
    return element;
  }

  function toActionsNode(actions) {
    if (!actions) {
      return null;
    }

    const actionsWrap = document.createElement('div');
    actionsWrap.className = 'page-header-actions';

    if (typeof actions === 'string') {
      actionsWrap.innerHTML = actions;
      return actionsWrap;
    }

    if (actions instanceof HTMLElement) {
      actionsWrap.appendChild(actions);
      return actionsWrap;
    }

    return null;
  }

  function getExistingOptions(main) {
    const existingHeader = main.querySelector(':scope > ' + HEADER_SELECTOR);
    const existingTitle = existingHeader ? existingHeader.querySelector('.page-title') : null;
    const existingBreadcrumb = existingHeader ? existingHeader.querySelector('.page-breadcrumb') : null;
    const existingSubtitle = existingHeader ? existingHeader.querySelector('.page-subtitle') : null;

    return {
      title: main.dataset.pageHeaderTitle || (existingTitle ? existingTitle.textContent.trim() : ''),
      breadcrumb: main.dataset.pageHeaderBreadcrumb || (existingBreadcrumb ? existingBreadcrumb.textContent.trim() : ''),
      subtitle: main.dataset.pageHeaderSubtitle || (existingSubtitle ? existingSubtitle.textContent.trim() : ''),
      actions: null
    };
  }

  function renderPageHeader(main, options) {
    if (!main) {
      return null;
    }

    const merged = Object.assign({}, getExistingOptions(main), options || {});
    if (!merged.title) {
      throw new Error('page_header: "title" is required');
    }

    const header = document.createElement('header');
    header.className = 'page-header';

    const content = document.createElement('div');
    content.className = 'w-full text-left';

    const titleEl = createTextElement('h1', 'page-title', merged.title);
    const breadcrumbEl = createTextElement('div', 'page-breadcrumb', merged.breadcrumb);
    const subtitleEl = createTextElement('p', 'page-subtitle', merged.subtitle);

    // The breadcrumb reads as a quiet location line above the title.
    if (breadcrumbEl) {
      content.appendChild(breadcrumbEl);
    }
    if (titleEl) {
      content.appendChild(titleEl);
    }
    if (subtitleEl) {
      content.appendChild(subtitleEl);
    }

    header.appendChild(content);

    const actionsNode = toActionsNode(merged.actions);
    if (actionsNode) {
      header.appendChild(actionsNode);
    }

    const existingHeader = main.querySelector(':scope > ' + HEADER_SELECTOR);

    // Page-wide controls (period, filters) live inside the header so content
    // starts sooner. A page marks its controls section with
    // data-header-controls; on re-render the same node moves to the new header.
    const controls = (existingHeader && existingHeader.querySelector(':scope > .page-header-controls > [data-header-controls]'))
      || main.querySelector('[data-header-controls]');
    if (controls) {
      const controlsWrap = document.createElement('div');
      controlsWrap.className = 'page-header-controls';
      controlsWrap.appendChild(controls);
      header.appendChild(controlsWrap);
      header.classList.add('page-header--with-controls');
    }
    if (existingHeader) {
      // The menu refreshes breadcrumbs after choosing the page's accent surface.
      header.classList.toggle('page-primary-accent', existingHeader.classList.contains('page-primary-accent'));
      existingHeader.replaceWith(header);
    } else {
      main.insertBefore(header, main.firstChild);
    }

    main.__pageHeaderState = merged;
    return header;
  }

  function updatePageHeader(main, partialOptions) {
    const previous = main && main.__pageHeaderState ? main.__pageHeaderState : {};
    return renderPageHeader(main, Object.assign({}, previous, partialOptions || {}));
  }

  window.renderPageHeader = renderPageHeader;
  window.updatePageHeader = updatePageHeader;
})();
